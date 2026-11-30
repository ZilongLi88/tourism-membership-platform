<?php

namespace App\Http\Controllers\Member;

use App\Queries\Member\MemberPortalRead;
use App\Queries\Member\MembershipRead;
use App\Queries\Member\TripsRead;
use App\Support\Application\HttpOperationContext;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use App\Support\Services\Clock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final readonly class PortalController
{
    public function __construct(private PrincipalResolver $principals, private HttpOperationContext $context, private Clock $clock,
        private MemberPortalRead $portal, private MembershipRead $membership, private TripsRead $trips) {}

    public function home(Request $request): Response
    {
        return $this->render($request, 'Member/home', 'dashboard');
    }

    public function trips(Request $request): Response
    {
        return $this->render($request, 'Member/Trips/Index', 'trips');
    }

    public function trip(Request $request, string $booking): Response
    {
        return $this->render($request, 'Member/Trips/Show', 'trip', $booking);
    }

    public function membership(Request $request): Response
    {
        return $this->render($request, 'Member/membership', 'membership');
    }

    public function suns(Request $request): Response
    {
        return $this->render($request, 'Member/suns', 'suns');
    }

    /** @param 'dashboard'|'trips'|'trip'|'membership'|'suns' $kind */
    private function render(Request $request, string $component, string $kind, ?string $booking = null): Response
    {
        $principal = $this->principals->require($request);
        abort_unless($principal->type === PrincipalType::Customer, 403);
        $actor = $this->context->actor($request);
        $input = $request->validate(['group' => ['sometimes', Rule::in(['upcoming', 'past', 'cancelled'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $group = $input['group'] ?? 'upcoming';
        $size = (int) ($input['per_page'] ?? 20);
        $page = (int) ($input['page'] ?? 1);
        $at = $this->clock->now();
        // All page evidence shares a read-only PostgreSQL snapshot; no GET can post domain facts.
        $data = DB::transaction(function () use ($kind, $principal, $actor, $at, $group, $size, $page, $booking) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return match ($kind) {
                'dashboard' => $this->portal->dashboard($principal->ownerId, $actor, $at)->toArray(),
                'trips' => $this->trips->page($principal->ownerId, $group, $at->setTimezone('Pacific/Auckland')->format('Y-m-d'), $size, $page),
                'trip' => $this->trips->detail($principal->ownerId, $actor, (string) $booking)->toArray(),
                'membership' => $this->membership->forCustomer($principal->ownerId, $at)->toArray(),
                'suns' => $this->portal->suns($principal->ownerId, $actor, $size, $page),
            };
        });

        return Inertia::render($component, [$kind => $data, ...($kind === 'trips' ? ['group' => $group] : [])]);
    }
}
