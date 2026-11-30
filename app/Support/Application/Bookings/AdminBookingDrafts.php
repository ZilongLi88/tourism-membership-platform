<?php

namespace App\Support\Application\Bookings;

use App\Support\Application\OperationKeys;
use App\Support\Application\PrincipalResolver;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Session-bound review transport only; S0 owns durable replay. Never stores client pricing. */
final readonly class AdminBookingDrafts
{
    public function __construct(private PrincipalResolver $principals, private OperationKeys $keys) {}

    public function begin(Request $request): string
    {
        $drafts = $request->session()->get('admin_booking_drafts', []);
        $drafts = array_filter($drafts, fn (array $d) => $d['expires'] >= time());
        if (count($drafts) >= 5) {
            array_shift($drafts);
        }
        $id = (string) Str::uuid();
        $drafts[$id] = ['account' => $this->principals->require($request)->accountId, 'session' => $request->session()->getId(),
            'expires' => time() + 1800, 'operation_key' => $this->keys->issue($request, 'admin.booking.create', $id),
            'customers' => [], 'departures' => [], 'preview' => null, 'command' => null, 'completed' => false];
        $request->session()->put('admin_booking_drafts', $drafts);

        return $id;
    }

    /** @return array<string,mixed> */
    public function get(Request $request, string $id): array
    {
        $d = $request->session()->get('admin_booking_drafts.'.$id);
        if (! is_array($d) || $d['expires'] < time() || $d['account'] !== $this->principals->require($request)->accountId || $d['session'] !== $request->session()->getId()) {
            throw ValidationException::withMessages(['intent' => 'This booking form is unavailable. Start a new form.']);
        }

        return $d;
    }

    /** @param array<string,mixed> $draft */
    public function save(Request $request, string $id, array $draft): void
    {
        $request->session()->put('admin_booking_drafts.'.$id, $draft);
    }

    /** Hydration only from our stored server command, never HTTP JSON.
     * @param array<string,mixed> $d */
    public function command(array $d, ?string $fingerprint = null): BookingRequest
    {
        $c = $d['command'];
        $identity = static fn (array $i) => new BookingIdentity($i['id'], $i['name'], $i['phone'], $i['evidence_reference'], $i['new_guest']);

        return new BookingRequest($c['id'], $c['departure_id'], $identity($c['booker']),
            array_map(fn (array $p) => new BookingTraveler($p['id'], $identity($p['traveler'])), $c['participants']), reviewedPricingFingerprint: $fingerprint);
    }
}
