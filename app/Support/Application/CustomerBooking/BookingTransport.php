<?php

namespace App\Support\Application\CustomerBooking;

use App\Enums\AuditActorKind;
use App\Support\Application\HttpOperationContext;
use App\Support\Application\OperationKeys;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Narrow Guest transport counterpart to A0. S0 remains the only durable replay authority. */
final readonly class BookingTransport
{
    public function __construct(private OperationKeys $keys, private PrincipalResolver $principals, private HttpOperationContext $http, private Clock $clock) {}

    public function digest(Request $r): string
    {
        return hash_hmac('sha256', 'customer-booking-v1:'.$r->session()->getId(), (string) config('app.key'));
    }

    /** @param array<string,mixed> $d */
    public function authorize(Request $r, array $d): void
    {
        $p = $this->principals->resolve($r);
        if ($d['mode'] === 'member') {
            abort_unless($p?->type === PrincipalType::Customer && $d['account'] === $p->accountId, 403);
            foreach ($d['people'] as $person) {
                abort_if($person['identity'] === 'self' && $person['id'] !== $p->ownerId, 403);
            }
            abort_unless(($d['people'][0]['identity'] ?? null) === 'self', 403);
        } else {
            abort_unless($p === null && $d['account'] === null, 403);
            foreach ($d['people'] as $person) {
                abort_unless($person['identity'] === 'declared_new', 403);
            }
        }
    }

    /** Build once from checked server draft; never hydrate authoritative inputs from request JSON.
     * @param array<string,mixed> $d
     * @return array<string,mixed> */
    public function prepare(Request $r, array $d): array
    {
        $this->authorize($r, $d);
        if (isset($d['command'])) {
            return $d;
        }
        $people = array_map(fn ($i) => (array) (new BookingIdentity($i['id'], $i['name'], $i['phone'], 'a8-declaration:'.$d['id'].':'.$this->digest($r), $i['identity'] === 'declared_new'))->json()->object(), $d['people']);
        $travelers = $d['input']['booker_travels'] ? $people : array_slice($people, 1);
        abort_if($travelers === [], 422);
        $d['command'] = ['id' => (string) Str::uuid(), 'departure_id' => $d['departure'], 'booker' => $people[0],
            'participants' => array_map(fn ($p) => ['id' => (string) Str::uuid(), 'traveler' => $p], $travelers),
            'guest_digest' => $d['mode'] === 'guest' ? $this->digest($r) : null];
        $d['operation_key'] = $d['mode'] === 'member' ? $this->keys->issue($r, 'customer.booking.create', $d['id']) : (string) Str::uuid();

        return $d;
    }

    /** @param array<string,mixed> $d */
    public function command(array $d, ?string $fingerprint = null): BookingRequest
    {
        $c = $d['command'];
        $identity = fn ($i) => new BookingIdentity($i['id'], $i['name'], $i['phone'], $i['evidence_reference'], $i['new_guest']);

        return new BookingRequest($c['id'], $c['departure_id'], $identity($c['booker']),
            array_map(fn ($p) => new BookingTraveler($p['id'], $identity($p['traveler'])), $c['participants']),
            guestSessionDigest: $c['guest_digest'], reviewedPricingFingerprint: $fingerprint, recheckDeclaredGuests: true);
    }

    /** @param array<string,mixed> $d */
    public function operation(Request $r, array $d, bool $preview = false): OperationContext
    {
        $this->authorize($r, $d);
        if (! $preview && (! is_string($r->input('operation_key')) || ! hash_equals($d['operation_key'], $r->input('operation_key')))) {
            throw ValidationException::withMessages(['operation_key' => '此确认页面已失效，请重新核对资料。']);
        }
        if (! $preview && $d['mode'] === 'member') {
            return $this->http->make($r, 'customer.booking.create', $d['id'], 'a8-booking-v1', new JsonObject((object) []));
        }
        $actor = $d['mode'] === 'member' ? $this->http->actor($r) : new ActorContext(AuditActorKind::System);
        $key = $preview ? 'preview:'.$d['id'] : 'http:'.hash('sha256', $this->digest($r)."\0customer.booking.create\0".$d['id']."\0".$d['operation_key']);

        return new OperationContext($key, $actor, 'a8-booking-v1', new JsonObject((object) []), $this->clock);
    }
}
