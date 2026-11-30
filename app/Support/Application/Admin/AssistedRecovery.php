<?php

namespace App\Support\Application\Admin;

use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** Bounded attended review coordinator. Cache transports encrypted state, never identity authority. */
final readonly class AssistedRecovery
{
    public function __construct(private ReviewGate $gate, private ServiceEvidence $evidence, private ServiceAccess $access, private AuditWriter $audit) {}

    public function start(Request $request): void
    {
        $this->gate->attempt($request);
        $this->exclusive(function () use ($request): void {
            $prior = $request->session()->get('assisted_recovery');
            if (is_array($prior)) {
                Cache::forget($this->cacheKey($prior['pair']));
            }
            $pair = bin2hex(random_bytes(32));
            $flow = ['pair' => $pair, 'session' => $this->session($request), 'expires' => time() + min(600, max(1, (int) config('admin-review.pair_seconds'))), 'continuation' => bin2hex(random_bytes(32))];
            $request->session()->put('assisted_recovery', $flow);
            $this->save($pair, ['session' => $flow['session'], 'expires' => $flow['expires']]);
        });
    }

    /** @return array{stage:string,pair:?string,continuation:?string} */
    public function page(Request $request): array
    {
        $this->gate->available();
        $flow = $this->current($request);
        if ($flow === null) {
            return ['stage' => $request->session()->has('assisted_recovery') ? 'expired' : 'start', 'pair' => null, 'continuation' => null];
        }
        $record = $this->load($flow['pair']);
        if ($record === null) {
            return ['stage' => 'expired', 'pair' => null, 'continuation' => null];
        }

        return ['stage' => isset($record['grant']) ? 'reset' : 'waiting', 'pair' => isset($record['grant']) ? null : $flow['pair'], 'continuation' => $flow['continuation']];
    }

    /** Admin receives only receipt status, never the reset token. */
    public function issue(OperationContext $operation, string $customer, string $pair, string $method, string $reference, string $reason): void
    {
        $this->gate->available();
        $this->exclusive(function () use ($operation, $customer, $pair, $method, $reference, $reason): void {
            $pending = $this->load($pair);
            if ($pending === null) {
                $this->refuse();
            }
            $digest = hash('sha256', $pair);
            $input = $this->evidence->input($operation, new JsonObject((object) ['customer' => $customer, 'pair_digest' => $digest, 'method' => $method, 'evidence_reference' => $reference, 'reason' => $reason]));
            $ids = new OperationIds;
            $result = (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($customer, $pending, $digest, $input, $ids, $method, $reference, $reason): stdClass {
                $this->access->admin($scope->connection, $scope->operation->actor);
                $c = DB::table('customers')->where('id', $customer)->lockForUpdate()->first();
                $a = DB::table('auth_accounts')->where('customer_id', $customer)->lockForUpdate()->first();
                if ($c === null || $c->registered_at === null || $a === null || $a->disabled_at !== null) {
                    $this->refuse();
                }
                DB::table('phone_otp_challenges')->where('customer_id', $customer)->orderBy('id')->lockForUpdate()->get();
                DB::table('customer_password_reset_grants')->where('customer_id', $customer)->orderBy('id')->lockForUpdate()->get();
                $replay = $this->evidence->replay($scope, SourceType::Customer, $customer, 'assisted-recovery.issued', $input);
                if ($replay !== null) {
                    return $replay;
                }
                if (DB::table('audit_logs')->where('action', 'assisted-recovery.issued')->where('after_values->result->pair_digest', $digest)->exists()) {
                    $this->refuse();
                }
                DB::table('customer_password_reset_grants')->where('auth_account_id', $a->id)->whereNull('consumed_at')->whereNull('invalidated_at')->update(['invalidated_at' => DB::raw('clock_timestamp()')]);
                $grant = $ids->for('grant');
                $audit = $ids->for('authorization');
                $this->audit->recordInTransaction($scope, $audit, new SourceReference(SourceType::AuthAccount, $a->id), 'password_reset_authorized', $reason, null,
                    new JsonObject((object) ['customer_id' => $customer, 'source' => 'admin_identity_review', 'grant_id' => $grant, 'identity_evidence_reference' => $reference, 'review_method' => $method, 'authorizing_account_id' => $scope->operation->actor->initiatingAccountId]));
                $now = CarbonImmutable::parse(DB::selectOne('SELECT clock_timestamp() AS now')->now);
                $expires = $now->addSeconds(min(300, max(1, (int) config('admin-review.grant_seconds'))))->min(CarbonImmutable::createFromTimestamp($pending['expires']));
                DB::table('customer_password_reset_grants')->insert(['id' => $grant, 'customer_id' => $customer, 'auth_account_id' => $a->id, 'authorization_audit_id' => $audit,
                    'token_digest' => hash('sha256', $this->secret($grant)), 'credential_state_digest' => $this->credential($a), 'session_binding_digest' => $pending['session'],
                    'created_at' => $now, 'expires_at' => $expires, 'source' => 'admin_identity_review']);
                $result = (object) ['grant' => $grant, 'customer' => $customer, 'account' => $a->id, 'expires' => $expires->getTimestamp(), 'pair_digest' => $digest];
                $this->evidence->record($scope, $ids, new SourceReference(SourceType::Customer, $customer), 'assisted-recovery.issued', $reason, $input, new JsonObject($result));

                return $result;
            });
            // Commit precedes transfer. Lost responses replay the same durable grant;
            // token is deterministically derived server-side and never stored in audit.
            if ($result->expires <= time() || ! DB::table('customer_password_reset_grants')->where('id', $result->grant)->where('source', 'admin_identity_review')->whereNull('consumed_at')->whereNull('invalidated_at')->whereRaw('expires_at > clock_timestamp()')->exists()) {
                $this->refuse();
            }
            $this->save($pair, [...$pending, ...(array) $result, 'expires' => min($pending['expires'], $result->expires)]);
        });
    }

    /** Server-only context for the separate A4 assisted reset entry.
     * @return array<string,mixed> */
    public function bound(Request $request): array
    {
        $this->gate->attempt($request);
        $flow = $this->current($request);
        if ($flow === null || ! is_string($request->input('continuation')) || ! hash_equals($flow['continuation'], $request->input('continuation'))) {
            $this->refuse();
        }
        $record = $this->load($flow['pair']);
        if ($record === null || ! isset($record['grant']) || ! hash_equals($flow['session'], $record['session'])) {
            $this->refuse();
        }

        return [...$record, 'secret' => $this->secret($record['grant']), 'pair' => $flow['pair']];
    }

    /** Called inside the reset owner's transaction, before consuming its proof. */
    /** @param array<string,mixed> $flow */
    public function lock(array $flow): stdClass
    {
        $c = DB::table('customers')->where('id', $flow['customer'])->lockForUpdate()->first();
        $a = DB::table('auth_accounts')->where('id', $flow['account'])->lockForUpdate()->first();
        if ($c === null || $c->registered_at === null || $a === null || $a->customer_id !== $c->id || $a->disabled_at !== null) {
            $this->refuse();
        }
        DB::table('phone_otp_challenges')->where('customer_id', $c->id)->orderBy('id')->lockForUpdate()->get();
        DB::table('customer_password_reset_grants')->where('customer_id', $c->id)->orderBy('id')->lockForUpdate()->get();
        $grant = DB::table('customer_password_reset_grants')->where('id', $flow['grant'])->where('customer_id', $c->id)->where('auth_account_id', $a->id)->where('source', 'admin_identity_review')->first();
        if ($grant === null) {
            $this->refuse();
        }
        $audit = DB::table('audit_logs')->where('id', $grant->authorization_audit_id)->where('entity_type', 'AuthAccount')->where('entity_id', $a->id)->where('action', 'password_reset_authorized')->where('actor_kind', 'Operator')->first();
        $e = $audit === null ? [] : json_decode($audit->after_values, true, 512, JSON_THROW_ON_ERROR);
        if (($e['source'] ?? null) !== 'admin_identity_review' || ($e['customer_id'] ?? null) !== $c->id || ($e['grant_id'] ?? null) !== $grant->id || empty($e['identity_evidence_reference'])) {
            $this->refuse();
        }

        return $a;
    }

    public function credential(stdClass $account): string
    {
        return hash_hmac('sha256', $account->id."\0".$account->password."\0".($account->disabled_at ?? ''), (string) config('authentication-proofs.key'));
    }

    /** @param array<string,mixed> $flow */
    public function finish(array $flow): void
    {
        Cache::forget($this->cacheKey($flow['pair']));
    }

    public function exclusive(Closure $work): mixed
    {
        $this->gate->available();
        if (! DB::selectOne("SELECT pg_try_advisory_lock(hashtextextended('a6-assisted-review-v1', 0)) AS acquired")->acquired) {
            throw new ServiceUnavailableHttpException;
        }
        try {
            return $work();
        } finally {
            DB::selectOne("SELECT pg_advisory_unlock(hashtextextended('a6-assisted-review-v1', 0))");
        }
    }

    /** @return array<string,mixed>|null */
    private function current(Request $request): ?array
    {
        $f = $request->session()->get('assisted_recovery');

        return is_array($f) && ($f['expires'] ?? 0) > time() && hash_equals($f['session'], $this->session($request)) ? $f : null;
    }

    /** @return array<string,mixed>|null */
    private function load(string $pair): ?array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $pair)) {
            return null;
        }
        $encrypted = Cache::get($this->cacheKey($pair));
        if (! is_string($encrypted)) {
            return null;
        }
        $data = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);

        return ($data['expires'] ?? 0) > time() ? $data : null;
    }

    /** @param array<string,mixed> $data */
    private function save(string $pair, array $data): void
    {
        Cache::put($this->cacheKey($pair), Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)), max(1, $data['expires'] - time()));
    }

    private function cacheKey(string $pair): string
    {
        return 'a6-pair:'.hash_hmac('sha256', $pair, (string) config('authentication-proofs.key'));
    }

    private function session(Request $r): string
    {
        return hash_hmac('sha256', 'a6-assisted:'.$r->session()->getId(), (string) config('authentication-proofs.key'));
    }

    private function secret(string $grant): string
    {
        return hash_hmac('sha256', 'a6-reset:'.$grant, (string) config('authentication-proofs.key'));
    }

    private function refuse(): never
    {
        throw new ApplicationError('invalid_authentication_proof');
    }
}
