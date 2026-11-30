<?php

namespace App\Support\Application\Registration;

use App\Enums\AuditActorKind;
use App\Models\AuthAccount;
use App\Services\CustomerService;
use App\Support\Application\IntendedDestination;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use App\Support\Authentication\ProofConsumption;
use App\Support\Authentication\ProofSecrets;
use App\Support\Customers\RegistrationData;
use App\Support\Customers\RegistrationIdentity;
use App\Support\Customers\RegistrationPhoneProof;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\SystemClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/** Anonymous enrollment authority stays server-side; credentials never enter the flow. */
final readonly class RegistrationFlow
{
    private const KEY = 'registration_flow';

    public function __construct(private EnrollmentIdentity $identities, private RegistrationLimiter $limiter,
        private FakeRegistrationSms $sms, private ProofSecrets $secrets, private ProofConsumption $proofs,
        private CustomerService $customers, private PrincipalResolver $principals, private IntendedDestination $destinations) {}

    /** @return array{stage: string, continuation: ?string, operation_key: ?string, restart_reason: ?string} */
    public function page(Request $request): array
    {
        $flow = $this->current($request);
        if ($flow === null) {
            return ['stage' => 'details', 'continuation' => null, 'operation_key' => null,
                'restart_reason' => $request->session()->has(self::KEY) ? 'intent_unavailable' : null];
        }
        $verified = $flow['challenge'] !== null && DB::table('phone_otp_challenges')->where('id', $flow['challenge'])
            ->whereNotNull('verified_at')->whereNull('invalidated_at')->whereNull('consumed_at')
            ->whereRaw('expires_at > clock_timestamp()')->exists();

        // A lost completion response can resume the same password-bound service replay.
        $committed = DB::table('audit_logs')->whereIn('action', ['customer.registered', 'customer.guest-registered'])
            ->whereRaw("after_values #>> '{request,arguments,identity,intent_id}' = ?", [$flow['identity']['intent_id']])->exists();

        $expired = ! $verified && ! $committed && $flow['challenge'] !== null
            && DB::table('phone_otp_challenges')->where('id', $flow['challenge'])
                ->whereRaw('expires_at <= clock_timestamp()')->exists();

        return ['stage' => ($verified || $committed) ? 'complete' : 'otp', 'continuation' => $flow['token'],
            'operation_key' => ($verified || $committed) ? $flow['operation'] : null,
            'restart_reason' => $expired ? 'proof_expired' : null];
    }

    public function start(Request $request, RegistrationData $data, ?string $handoff): void
    {
        $this->exclusive(function () use ($request, $data, $handoff): void {
            $this->limiter->attempt($request, 'details', $data->name."\0".$data->dateOfBirth."\0".$request->ip());
            $identity = $handoff === null ? $this->identities->newIdentity($data) : $this->identities->guest($handoff, $data);
            $session = $this->sessionDigest($request);
            if ($identity->customerId !== null) {
                // One browser owns this approved handoff. A6 remains the only future issuer.
                $key = 'guest-enrollment:'.$identity->guestApprovalId;
                if (! Cache::add($key, $session, $identity->expiresAt) && Cache::get($key) !== $session) {
                    throw new ApplicationError('invalid_guest_approval');
                }
            }
            $old = $this->current($request);
            if ($old !== null) {
                $this->invalidate($old['challenge']);
            }
            $request->session()->put(self::KEY, [
                'identity' => json_decode($identity->json()->json, true, 512, JSON_THROW_ON_ERROR),
                'session' => $session, 'token' => bin2hex(random_bytes(32)),
                'operation' => bin2hex(random_bytes(32)), 'challenge' => null,
            ]);
        });
    }

    public function restart(Request $request): void
    {
        $this->exclusive(function () use ($request): void {
            $flow = $this->bound($request);
            $this->invalidate($flow['challenge']);
            $request->session()->forget(self::KEY);
        });
    }

    public function send(Request $request): void
    {
        $this->exclusive(function () use ($request): void {
            $flow = $this->bound($request);
            $identity = $this->identity($flow);
            $this->limiter->attempt($request, 'send', $identity->data->phone);
            // Destination cooldown survives replacing an intent/session and shared phones.
            $cooldown = 'registration:cooldown:'.hash_hmac('sha256', $identity->data->phone, (string) config('app.key'));
            if (! Cache::add($cooldown, true, max(1, (int) config('registration.resend_seconds')))) {
                throw new TooManyRequestsHttpException((int) config('registration.resend_seconds'));
            }
            $id = (string) Str::uuid();
            $code = $this->secrets->code();
            DB::transaction(function () use ($identity, $flow, $id, $code): void {
                if ($identity->customerId !== null) {
                    DB::table('customers')->where('id', $identity->customerId)->lockForUpdate()->first();
                }
                // Invalidate even expired live rows before the partial unique index allows replacement.
                DB::table('phone_otp_challenges')->where('purpose', 'registration')->where('intent_id', $identity->intentId)
                    ->whereNull('consumed_at')->whereNull('invalidated_at')->update(['invalidated_at' => DB::raw('clock_timestamp()')]);
                $created = CarbonImmutable::parse(DB::selectOne('SELECT clock_timestamp() AS now')->now);
                if ($identity->expiresAt->lessThanOrEqualTo($created)) {
                    throw new ApplicationError('invalid_authentication_proof');
                }
                DB::table('phone_otp_challenges')->insert([
                    'id' => $id, 'purpose' => 'registration', 'customer_id' => $identity->customerId,
                    'intent_id' => $identity->intentId, 'phone_e164' => $identity->data->phone,
                    'context_digest' => $identity->contextDigest(), 'session_binding_digest' => $flow['session'],
                    'code_mac' => $this->secrets->mac($code, $id, 'registration', $identity->data->phone, $identity->contextDigest()),
                    'key_id' => config('authentication-proofs.key_id'), 'created_at' => $created,
                    'expires_at' => $created->addSeconds(max(1, (int) config('registration.otp_seconds')))->min($identity->expiresAt),
                    'attempt_limit' => max(1, (int) config('registration.otp_attempts')),
                ]);
            }, 3);
            $request->session()->put(self::KEY.'.challenge', $id);
            // A failed/uncertain send stays unverified; controlled resend replaces it.
            $this->sms->send($identity->data->phone, $code);
            DB::table('phone_otp_challenges')->where('id', $id)->whereNull('invalidated_at')->whereNull('consumed_at')
                ->update(['sent_at' => DB::raw('clock_timestamp()')]);
            app(LocalRegistrationOtpCapture::class)->capture($id, $identity->data->phone, $code);
        });
    }

    public function verify(Request $request, #[\SensitiveParameter] string $code): void
    {
        $this->exclusive(function () use ($request, $code): void {
            $flow = $this->bound($request);
            $identity = $this->identity($flow);
            $this->limiter->attempt($request, 'verify', $identity->data->phone);
            if ($flow['challenge'] === null || ! $this->proofs->verifyOtp($this->operation((string) Str::uuid()),
                $flow['challenge'], 'registration', $identity->contextDigest(), $flow['session'], $code)) {
                throw new ApplicationError('invalid_authentication_proof');
            }
        });
    }

    public function complete(Request $request, #[\SensitiveParameter] string $password): string
    {
        return $this->exclusive(function () use ($request, $password): string {
            $flow = $this->bound($request);
            $key = $request->input('operation_key');
            if (! is_string($key) || ! hash_equals($flow['operation'], $key) || $flow['challenge'] === null) {
                throw new ApplicationError('invalid_authentication_proof');
            }
            $identity = $this->identity($flow);
            $this->limiter->attempt($request, 'complete', $identity->intentId);
            $proof = new RegistrationPhoneProof($flow['challenge'], $flow['session']);
            // A committed receipt must be replayed through CustomerService, not treated
            // as a fresh identity conflict. This query grants no authentication authority.
            $replay = DB::table('audit_logs')->whereIn('action', ['customer.registered', 'customer.guest-registered'])
                ->whereRaw("after_values #>> '{request,arguments,identity,intent_id}' = ?", [$identity->intentId])->exists();
            if (! $replay && $identity->customerId === null) {
                $this->identities->assertNoConflict($identity->data);
            }
            $operation = $this->operation('a3-registration:'.$flow['operation']);
            // No outer DB transaction: the domain service owns its atomic mutation/replay.
            $receipt = $identity->customerId === null
                ? $this->customers->registerNew($operation, $identity, $proof, $password)
                : $this->customers->registerVerifiedGuest($operation, $identity, $proof, $password);
            $account = AuthAccount::query()->where('id', $receipt->auth_account_id)->where('customer_id', $receipt->customer_id)
                ->whereNull('operator_id')->whereNull('disabled_at')->first();
            if ($account === null) {
                throw new ApplicationError('registration_requires_review');
            }
            $guard = Auth::guard('web');
            if (! $guard instanceof SessionGuard) {
                throw new LogicException('Registration requires the web guard.');
            }
            // Save the original bound flow before session migration, supporting uncertain commit replay.
            $request->session()->save();
            try {
                $guard->login($account, false);
                $request->session()->regenerate();
                $principal = $this->principals->require($request);
                if ($principal->type !== PrincipalType::Customer || $principal->accountId !== $receipt->auth_account_id) {
                    throw new ApplicationError('registration_requires_review');
                }
                $request->session()->put('password_hash_web', $guard->hashPasswordForCookie($account->getAuthPassword()));
                $intended = $request->session()->pull('url.intended');
                $destination = is_string($intended) ? $this->destinations->accept(explode('?', $intended, 2)[0], $principal, ['member.home']) : null;
                $request->session()->forget([self::KEY, 'customer_login_flow']);

                return $destination ?? '/member';
            } catch (Throwable $error) {
                $guard->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                throw $error;
            }
        });
    }

    /** @return array{identity: array<string, mixed>, session: string, token: string, operation: string, challenge: ?string}|null */
    private function current(Request $request): ?array
    {
        $flow = $request->session()->get(self::KEY);
        if (! is_array($flow) || ! is_array($flow['identity'] ?? null)
            || ! is_string($flow['session'] ?? null) || ! is_string($flow['token'] ?? null) || ! is_string($flow['operation'] ?? null)
            || ! array_key_exists('challenge', $flow) || ($flow['challenge'] !== null && ! is_string($flow['challenge']))
            || ! hash_equals($flow['session'], $this->sessionDigest($request))
            || CarbonImmutable::parse($flow['identity']['expires_at'])->isPast()) {
            return null;
        }

        return $flow;
    }

    /** @return array{identity: array<string, mixed>, session: string, token: string, operation: string, challenge: ?string} */
    private function bound(Request $request): array
    {
        $flow = $this->current($request);
        $token = $request->input('continuation');
        if ($flow === null || ! is_string($token) || ! hash_equals($flow['token'], $token)) {
            throw new ApplicationError('invalid_authentication_proof');
        }
        // Profile changes must restart; do not silently ignore changed phone/target inputs.
        foreach (['name', 'phone', 'date_of_birth', 'email', 'home_address', 'customer_id', 'auth_account_id', 'handoff'] as $field) {
            if ($request->exists($field)) {
                throw new ApplicationError('idempotency_conflict');
            }
        }

        return $flow;
    }

    /** @param array{identity: array<string, mixed>} $flow */
    private function identity(array $flow): RegistrationIdentity
    {
        $i = $flow['identity'];
        $d = $i['profile'];

        return new RegistrationIdentity($i['intent_id'], new RegistrationData($d['display_name'], $d['phone'], $d['date_of_birth'], $d['email'], $d['home_address']),
            $i['evidence_reference'], CarbonImmutable::parse($i['expires_at']), $i['customer_id'], $i['approval_id'], $i['referral_id']);
    }

    private function sessionDigest(Request $request): string
    {
        return hash_hmac('sha256', 'a3-enrollment:'.$request->session()->getId(), (string) config('app.key'));
    }

    private function operation(string $key): OperationContext
    {
        return new OperationContext($key, new ActorContext(AuditActorKind::System), 'a3-registration-v1', new JsonObject((object) []), new SystemClock);
    }

    private function invalidate(?string $id): void
    {
        if ($id !== null) {
            DB::table('phone_otp_challenges')->where('id', $id)->whereNull('consumed_at')->whereNull('invalidated_at')
                ->update(['invalidated_at' => DB::raw('clock_timestamp()')]);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function exclusive(Closure $work): mixed
    {
        $this->sms->available();
        // Coarse technical application mutex: all A3 entry points take it first.
        // Session-scoped advisory lock survives separate short transactions, never
        // holds a DB transaction across delivery, and prevents concurrent A3 conflict checks.
        if (! DB::selectOne("SELECT pg_try_advisory_lock(hashtextextended('a3-enrollment-coordinator-v1', 0)) AS acquired")->acquired) {
            throw new ServiceUnavailableHttpException;
        }
        try {
            return $work();
        } catch (QueryException $error) {
            // Database wall-clock steps (or a boundary crossed during an update)
            // must not weaken immutable proof timestamps or expose SQL. The
            // owning short transaction has already rolled back; retry the same intent.
            if (($error->errorInfo[0] ?? null) === '23514'
                && str_contains($error->errorInfo[2] ?? '', '"ck_phone_otp_times"')) {
                throw new ServiceUnavailableHttpException;
            }
            throw $error;
        } finally {
            DB::selectOne("SELECT pg_advisory_unlock(hashtextextended('a3-enrollment-coordinator-v1', 0))");
        }
    }
}
