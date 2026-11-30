<?php

namespace App\Support\Application\Recovery;

use App\Enums\AuditActorKind;
use App\Models\AuthAccount;
use App\Support\Application\Admin\AssistedRecovery;
use App\Support\Application\PrincipalResolver;
use App\Support\Authentication\IdentityLookup;
use App\Support\Authentication\PhoneNumber;
use App\Support\Authentication\ProofConsumption;
use App\Support\Authentication\ProofSecrets;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\SystemClock;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Technical authentication only. All targets and proof context remain server-side. */
final readonly class RecoveryFlow
{
    public function __construct(private IdentityLookup $lookup, private PrincipalResolver $principals,
        private RecoveryLimiter $limiter, private FakeRecoverySms $sms,
        private ProofSecrets $secrets, private ProofConsumption $proofs, private AuditWriter $audit) {}

    /** @return array{stage: string, continuation: ?string} */
    public function page(Request $request, bool $phone = false): array
    {
        $flow = $this->current($request, $phone);

        return ['stage' => $flow['stage'] ?? 'identity', 'continuation' => $flow['token'] ?? null];
    }

    public function start(Request $request, string $name, string $dob): void
    {
        $this->limiter->attempt($request, 'identity', $name."\0".$dob."\0".$request->ip());
        $selection = $this->lookup->customer($name, $dob);
        $flow = $this->fresh($request, false);
        $flow['name'] = $name;
        $flow['dob'] = $dob;
        $flow['stage'] = $selection->ambiguous ? 'disambiguate' : 'otp';
        if ($selection->ambiguous) {
            $flow['expires'] = time() + (int) config('recovery.continuation_seconds');
        } else {
            $flow = $this->select($flow, $selection->account);
        }
        $request->session()->put('recovery_flow', $flow);
    }

    public function disambiguate(Request $request, string $phone): void
    {
        $flow = $this->bound($request, false);
        $this->limiter->attempt($request, 'identity', $flow['name']."\0".$flow['dob']."\0".$request->ip());
        if ($flow['stage'] !== 'disambiguate') {
            $this->refuse();
        }
        $selection = $this->lookup->customer($flow['name'], $flow['dob'], $phone);
        $flow = $this->select($flow, $selection->account);
        $flow['stage'] = $flow['account'] === null ? 'help' : 'otp';
        $flow['token'] = bin2hex(random_bytes(32));
        $request->session()->put('recovery_flow', $flow);
    }

    public function help(Request $request): void
    {
        $request->session()->forget('recovery_flow');
        $flow = $this->fresh($request, false);
        $flow['stage'] = 'help';
        $request->session()->put('recovery_flow', $flow);
    }

    /** Request and delivery have separate DB mutation steps; never a network transaction. */
    public function send(Request $request, bool $phone = false): void
    {
        $this->exclusive(function () use ($request, $phone): void {
            if ($phone) {
                $principal = $this->principals->require($request);
                $flow = $this->fresh($request, true);
                $flow = $this->select($flow, AuthAccount::query()->find($principal->accountId), true);
                if ($flow['account'] === null) {
                    $this->refuse();
                }
            } else {
                $flow = $this->bound($request, false);
                if ($flow['stage'] !== 'otp') {
                    $this->refuse();
                }
            }
            $this->limiter->attempt($request, 'send', $flow['phone'] ?? $flow['intent']);
            if ($flow['account'] === null) {
                return;
            } // Identical public acknowledgement, no false authority.
            $cooldown = 'recovery:cooldown:'.hash_hmac('sha256', $flow['phone'], (string) config('app.key'));
            if (! Cache::add($cooldown, true, max(1, (int) config('recovery.resend_seconds')))) {
                throw new TooManyRequestsHttpException((int) config('recovery.resend_seconds'));
            }
            $id = (string) Str::uuid();
            $code = $this->secrets->code();
            $this->transaction(function (TransactionScope $scope) use ($flow, $id, $code, $phone): void {
                $this->lock($flow, $phone);
                DB::table('phone_otp_challenges')->where('auth_account_id', $flow['account'])->where('purpose', $flow['purpose'])
                    ->whereNull('consumed_at')->whereNull('invalidated_at')->update(['invalidated_at' => DB::raw('clock_timestamp()')]);
                $now = $this->now();
                DB::table('phone_otp_challenges')->insert([
                    'id' => $id, 'purpose' => $flow['purpose'], 'customer_id' => $flow['customer'], 'auth_account_id' => $flow['account'],
                    'intent_id' => $flow['intent'], 'phone_e164' => $flow['phone'], 'context_digest' => $flow['context'],
                    'session_binding_digest' => $flow['session'], 'code_mac' => $this->secrets->mac($code, $id, $flow['purpose'], $flow['phone'], $flow['context']),
                    'key_id' => config('authentication-proofs.key_id'), 'created_at' => $now,
                    'expires_at' => $now->addSeconds((int) config('recovery.otp_seconds'))->min(CarbonImmutable::createFromTimestamp($flow['expires'])),
                    'attempt_limit' => (int) config('recovery.otp_attempts'),
                ]);
            });
            $flow['challenge'] = $id;
            $flow['stage'] = 'otp';
            $request->session()->put($phone ? 'phone_flow' : 'recovery_flow', $flow);
            $this->sms->send($flow['phone'], $code);
            DB::table('phone_otp_challenges')->where('id', $id)->whereNull('invalidated_at')->whereNull('consumed_at')
                ->update(['sent_at' => DB::raw('clock_timestamp()')]);
        });
    }

    public function verify(Request $request, string $code, bool $phone = false): void
    {
        $this->exclusive(function () use ($request, $code, $phone): void {
            $flow = $this->bound($request, $phone);
            $this->limiter->attempt($request, 'verify', $flow['phone'] ?? $flow['intent']);
            if ($flow['stage'] !== 'otp' || $flow['challenge'] === null ||
                ! $this->proofs->verifyOtp($this->operation(), $flow['challenge'], $flow['purpose'], $flow['context'], $flow['session'], $code)) {
                $this->refuse();
            }
            $grantId = (string) Str::uuid();
            $token = $this->secrets->resetToken();
            $this->transaction(function (TransactionScope $scope) use ($flow, $phone, $grantId, $token): void {
                [$customer, $account] = $this->lock($flow, $phone);
                $this->proofs->consumeOtpInTransaction($scope, $flow['challenge'], $flow['purpose'], $flow['context'], $flow['session']);
                if ($phone) {
                    $before = $this->identity($customer->id);
                    DB::table('customers')->where('id', $customer->id)->update(['phone_verified_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
                    $this->audit->recordInTransaction($scope, (string) Str::uuid(), new SourceReference(SourceType::Customer, $customer->id),
                        'customer_identity_changed', 'Authenticated current-phone proof consumed', $before, $this->identity($customer->id));

                    return;
                }
                DB::table('customer_password_reset_grants')->where('auth_account_id', $account->id)->whereNull('consumed_at')->whereNull('invalidated_at')
                    ->update(['invalidated_at' => DB::raw('clock_timestamp()')]);
                $auditId = (string) Str::uuid();
                $this->audit->recordInTransaction($scope, $auditId, new SourceReference(SourceType::AuthAccount, $account->id),
                    'password_reset_authorized', 'Resolved Customer recovery proof consumed', null,
                    new JsonObject((object) ['customer_id' => $customer->id, 'source' => 'phone_otp', 'grant_id' => $grantId, 'challenge_id' => $flow['challenge']]));
                $now = $this->now();
                DB::table('customer_password_reset_grants')->insert([
                    'id' => $grantId, 'customer_id' => $customer->id, 'auth_account_id' => $account->id, 'authorization_audit_id' => $auditId,
                    'token_digest' => hash('sha256', $token), 'credential_state_digest' => $this->credential($account),
                    'session_binding_digest' => $flow['session'], 'created_at' => $now,
                    'expires_at' => $now->addSeconds((int) config('recovery.grant_seconds'))->min(CarbonImmutable::createFromTimestamp($flow['expires'])), 'source' => 'phone_otp',
                ]);
            }, $phone ? new ActorContext(AuditActorKind::System, initiatingCustomerId: $flow['customer'], initiatingAccountId: $flow['account']) : null);
            if ($phone) {
                $request->session()->forget('phone_flow');
            } else {
                $flow['stage'] = 'reset';
                $flow['grant'] = $grantId;
                $flow['secret'] = Crypt::encryptString($token);
                $request->session()->put('recovery_flow', $flow);
            }
        });
    }

    public function reset(Request $request, #[\SensitiveParameter] string $password): void
    {
        $this->exclusive(function () use ($request, $password): void {
            $flow = $this->bound($request, false);
            $this->limiter->attempt($request, 'complete', $flow['intent']);
            if ($flow['stage'] !== 'reset' || ! isset($flow['grant'], $flow['secret'])) {
                $this->refuse();
            }
            $this->transaction(function (TransactionScope $scope) use ($flow, $password): void {
                [, $account] = $this->lock($flow, false);
                $this->proofs->consumeResetInTransaction($scope, $flow['grant'], Crypt::decryptString($flow['secret']), $this->credential($account), $flow['session']);
                $this->replacePassword($scope, $account, $password);
            });
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        });
    }

    /** @return array<string, mixed> */
    private function fresh(Request $request, bool $phone): array
    {
        return ['stage' => 'otp', 'token' => bin2hex(random_bytes(32)), 'intent' => (string) Str::uuid(),
            'expires' => time() + (int) config('recovery.intent_seconds'), 'session' => $this->session($request),
            'purpose' => $phone ? 'phone_change' : 'password_reset', 'customer' => null, 'account' => null,
            'phone' => null, 'challenge' => null, 'context' => '', 'credential' => '', 'name' => '', 'dob' => ''];
    }

    /** @param array<string, mixed> $flow
     * @return array<string, mixed> */
    private function select(array $flow, ?AuthAccount $account, bool $phone = false): array
    {
        $customer = $account?->customer;
        try {
            $supported = $customer !== null && PhoneNumber::parse($customer->phone ?? '')->supportsPhaseOneOtp;
        } catch (InvalidArgumentException) {
            $supported = false;
        }
        if ($account === null || $account->disabled_at !== null || $customer === null || $customer->registered_at === null || ! $supported
            || ($phone ? $customer->getAttribute('phone_verified_at') !== null : $customer->getAttribute('phone_verified_at') === null)) {
            return $flow;
        }
        $flow['customer'] = (string) $customer->getKey();
        $flow['account'] = (string) $account->getKey();
        $flow['phone'] = $customer->phone;
        $row = DB::table('auth_accounts')->where('id', $account->getKey())->first();
        $flow['credential'] = $this->credential($row);
        $flow['context'] = $this->context($flow, DB::table('customers')->where('id', $customer->getKey())->first());

        return $flow;
    }

    /** @param array<string, mixed> $flow
     * @return array{stdClass, stdClass} */
    private function lock(array $flow, bool $phone): array
    {
        $customer = DB::table('customers')->where('id', $flow['customer'])->lockForUpdate()->first();
        $account = DB::table('auth_accounts')->where('id', $flow['account'])->lockForUpdate()->first();
        if ($customer === null || $account === null || $account->customer_id !== $customer->id || $account->disabled_at !== null
            || $customer->registered_at === null || $customer->phone !== $flow['phone']
            || ($phone ? $customer->phone_verified_at !== null : $customer->phone_verified_at === null)
            || ! hash_equals($flow['credential'], $this->credential($account)) || ! hash_equals($flow['context'], $this->context($flow, $customer))) {
            $this->refuse();
        }
        // Complete ordered set before consumers/triggers revisit individual proofs.
        DB::table('phone_otp_challenges')->where('customer_id', $customer->id)->orderBy('id')->lockForUpdate()->get();
        DB::table('customer_password_reset_grants')->where('customer_id', $customer->id)->orderBy('id')->lockForUpdate()->get();

        return [$customer, $account];
    }

    private function credential(stdClass $account): string
    {
        return hash_hmac('sha256', $account->id."\0".$account->password."\0".($account->disabled_at ?? ''), (string) config('authentication-proofs.key'));
    }

    /** @param array<string, mixed> $flow */
    private function context(array $flow, stdClass $customer): string
    {
        return hash_hmac('sha256', json_encode([$flow['purpose'], $flow['intent'], $flow['customer'], $flow['account'], $flow['phone'],
            $flow['credential'], $customer->display_name, $customer->date_of_birth, $customer->phone_verified_at], JSON_THROW_ON_ERROR), (string) config('authentication-proofs.key'));
    }

    /** Separate reviewed authority entry; normal phone lock/OTP source stays unchanged. */
    public function resetAssisted(Request $request, #[\SensitiveParameter] string $password, AssistedRecovery $assisted): void
    {
        $assisted->exclusive(function () use ($request, $password, $assisted): void {
            $flow = $assisted->bound($request);
            $this->limiter->attempt($request, 'complete', $flow['grant']);
            $this->transaction(function (TransactionScope $scope) use ($flow, $password, $assisted): void {
                $account = $assisted->lock($flow);
                $this->proofs->consumeResetInTransaction($scope, $flow['grant'], $flow['secret'], $assisted->credential($account), $flow['session']);
                $this->replacePassword($scope, $account, $password);
            });
            $assisted->finish($flow);
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        });
    }

    private function replacePassword(TransactionScope $scope, stdClass $account, #[\SensitiveParameter] string $password): void
    {
        $model = AuthAccount::query()->findOrFail($account->id);
        $model->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        DB::table('sessions')->where('user_id', $account->id)->delete();
        $this->audit->recordInTransaction($scope, (string) Str::uuid(), new SourceReference(SourceType::AuthAccount, $account->id),
            'customer_password_reset', 'One-time recovery grant consumed; account sessions revoked');
    }

    /** @return array<string, mixed>|null */
    private function current(Request $request, bool $phone): ?array
    {
        $flow = $request->session()->get($phone ? 'phone_flow' : 'recovery_flow');
        if (! is_array($flow) || ($flow['expires'] ?? 0) <= time() || ! is_string($flow['session'] ?? null)
            || ! hash_equals($flow['session'], $this->session($request))) {
            return null;
        }

        return $flow;
    }

    /** @return array<string, mixed> */
    private function bound(Request $request, bool $phone): array
    {
        $flow = $this->current($request, $phone);
        $token = $request->input('continuation');
        if ($flow === null || ! is_string($token) || ! hash_equals($flow['token'], $token)) {
            $this->refuse();
        }
        if ($phone) {
            $principal = $this->principals->require($request);
            if ($principal->accountId !== $flow['account']) {
                $this->refuse();
            }
        }

        return $flow;
    }

    private function session(Request $request): string
    {
        return hash_hmac('sha256', 'a4:'.$request->session()->getId(), (string) config('authentication-proofs.key'));
    }

    private function identity(string $id): JsonObject
    {
        $row = DB::table('customers')->where('id', $id)->selectRaw("json_build_object('display_name',display_name,'date_of_birth',date_of_birth,'phone',phone,'phone_verified_at',phone_verified_at)::text AS evidence")->first();

        return new JsonObject(json_decode($row->evidence, false, 512, JSON_THROW_ON_ERROR));
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse(DB::selectOne('SELECT clock_timestamp() AS now')->now);
    }

    private function refuse(): never
    {
        throw new ApplicationError('invalid_authentication_proof');
    }

    private function operation(?ActorContext $actor = null): OperationContext
    {
        return new OperationContext('a4:'.Str::uuid(), $actor ?? new ActorContext(AuditActorKind::System), 'a4-v1', new JsonObject((object) []), new SystemClock);
    }

    /** @param Closure(TransactionScope): void $work */
    private function transaction(Closure $work, ?ActorContext $actor = null): void
    {
        (new Transactions(DB::connection()))->run($this->operation($actor), $work);
    }

    /** @param Closure(): void $work */
    private function exclusive(Closure $work): void
    {
        $this->sms->available();
        if (! DB::selectOne("SELECT pg_try_advisory_lock(hashtextextended('a4-proof-coordinator-v1', 0)) AS acquired")->acquired) {
            throw new ServiceUnavailableHttpException;
        }
        try {
            $work();
        } finally {
            DB::selectOne("SELECT pg_advisory_unlock(hashtextextended('a4-proof-coordinator-v1', 0))");
        }
    }
}
