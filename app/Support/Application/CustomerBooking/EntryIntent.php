<?php

namespace App\Support\Application\CustomerBooking;

use App\Support\Application\PrincipalResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Session-only drafts. No durable mutation, pricing authority or public Customer identifiers. */
final readonly class EntryIntent
{
    public function __construct(private PrincipalResolver $principals) {}

    /** @return array<string,mixed> */
    public function create(Request $request, string $departure, string $mode): array
    {
        $all = $request->session()->get('booking_entry', []);
        $all = array_filter($all, fn ($d) => $d['expires'] > time() || $this->committed($d));
        while (count(array_filter($all, fn ($d) => ! $this->committed($d))) >= 5) {
            foreach ($all as $key => $draft) {
                if (! $this->committed($draft)) {
                    unset($all[$key]);
                    break;
                }
            }
        }
        $id = (string) Str::uuid();
        $d = ['id' => $id, 'purpose' => 'customer-booking-entry-v1', 'session' => $request->session()->getId(),
            'account' => $this->principals->resolve($request)?->accountId, 'mode' => $mode, 'departure' => $departure,
            'expires' => time() + (int) config('booking-entry.intent_seconds'), 'state' => 'editing', 'people' => [],
            'input' => ['name' => '', 'phone' => '', 'booker_travels' => true, 'travelers' => []]];
        $all[$id] = $d;
        $request->session()->put('booking_entry', $all);

        return $d;
    }

    /** @return array<string,mixed> */
    public function get(Request $request, string $id, string $mode): array
    {
        $d = $request->session()->get('booking_entry.'.$id);
        abort_unless(is_array($d) && ($d['purpose'] ?? null) === 'customer-booking-entry-v1' && $d['mode'] === $mode
            && $d['session'] === $request->session()->getId() && $d['account'] === $this->principals->resolve($request)?->accountId
            && (! isset($d['result']) || ($d['receipt_purpose'] ?? null) === 'customer-booking-result-v1')
            && ($d['expires'] > time() || $this->committed($d)), 404);

        return $d;
    }

    /** Server-held Booking ID only. Enables durable replay after an uncertain HTTP response.
     * @param array<string,mixed> $d */
    public function committed(array $d): bool
    {
        return isset($d['result']) || (isset($d['command']['id']) && DB::table('bookings')->where('id', $d['command']['id'])->exists());
    }

    /** @param array<string,mixed> $d */
    public function save(Request $request, array $d): void
    {
        $request->session()->put('booking_entry.'.$d['id'], $d);
    }

    public function path(string $mode, string $id): string
    {
        return ($mode === 'member' ? '/member/booking/' : '/booking/guest/').$id;
    }
}
