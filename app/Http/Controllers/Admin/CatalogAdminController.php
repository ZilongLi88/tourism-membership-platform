<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\CatalogMutationRequest;
use App\Policies\AdminCatalogPolicy;
use App\Queries\Admin\CatalogAdminRead;
use App\Services\TourService;
use App\Support\Application\OperationKeys;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\SourceType;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Ramsey\Uuid\Uuid;

final readonly class CatalogAdminController
{
    public function __construct(private AdminCatalogPolicy $policy, private CatalogAdminRead $read, private OperationKeys $keys, private Clock $clock) {}

    public function index(Request $request): Response
    {
        $this->policy->authorize($request, 'view')->authorize();
        $page = $this->page($request);
        $departures = $request->routeIs('admin.departures.index');

        $request->session()->setPreviousUrl($request->url());

        return Inertia::render('Admin/Catalog/Index', ['kind' => $departures ? 'departures' : 'tours',
            'records' => $this->snapshot(fn () => $departures ? $this->read->departures(null, $page, $this->clock->now()) : $this->read->tours($page, $this->clock->now()))]);
    }

    public function show(Request $request): Response
    {
        $tour = $request->route('tour');
        $departure = $request->route('departure');
        $this->policy->authorize($request, 'view')->authorize();
        $data = $this->snapshot(fn () => $departure === null
            ? ['tour' => $this->read->tour((string) $tour), 'departures' => $this->read->departures($tour, $this->page($request), $this->clock->now())]
            : ['departure' => $this->read->departure($departure, $this->clock->now())]);
        if ($departure !== null) {
            $data['operations'] = [];
            foreach (['publish', 'cancel'] as $action) {
                $data['operations'][$action] = $data['departure']['can_'.$action] ? $this->keys->issue($request, 'catalog.departure.'.$action, $departure) : null;
            }
        }

        // Laravel does not remember XHR GETs. Keep A0's safe form-return on this authorized page.
        $request->session()->setPreviousUrl($request->url());

        return Inertia::render('Admin/Catalog/Show', $data);
    }

    public function form(Request $request): Response
    {
        $tour = $request->route('tour');
        $departure = $request->route('departure');
        $action = (string) $request->route('catalog_action');
        $this->policy->authorize($request, $action)->authorize();
        $data = ['action' => $action, 'tour' => $tour === null ? null : $this->read->tour($tour),
            'departure' => $departure === null ? null : $this->read->departure($departure, $this->clock->now())];
        if ($departure !== null && ! $data['departure']['can_amend']) {
            throw new ApplicationError('invalid_departure_state');
        }
        $data['operation_key'] = $this->keys->issue($request, 'catalog.'.$action, $departure ?? $tour);

        $request->session()->setPreviousUrl($request->url());

        return Inertia::render('Admin/Catalog/Form', $data);
    }

    public function mutate(CatalogMutationRequest $request, TourService $service): RedirectResponse
    {
        $tour = $request->route('tour');
        $departure = $request->route('departure');
        $action = $request->action();
        // Resolve server route resources; input cannot override IDs or parentage.
        if ($tour !== null) {
            $this->read->tour($tour);
        }
        if ($departure !== null) {
            $this->read->departure($departure, $this->clock->now());
        }
        $operation = $request->operationContext('catalog.'.$action, $departure ?? $tour, 'a7-catalog-v1', new JsonObject((object) []));
        $input = $request->validated();
        // Stable server identity survives double submission without accepting a browser-selected UUID.
        $id = str_ends_with($action, '.create') ? Uuid::uuid5(Uuid::NAMESPACE_URL, 'catalog:'.$operation->operationKey)->toString() : ($departure ?? (string) $tour);
        $prices = array_intersect_key($input, array_flip(['capacity', 'tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount']));
        if (isset($prices['capacity'])) {
            $prices['capacity'] = (int) $prices['capacity'];
        }
        match ($action) {
            'tour.create' => $service->createTour($operation, $id, $input['title'], $input['description'] ?? null),
            'tour.amend' => $service->amendCatalog($operation, SourceType::Tour, $id, ['title' => $input['title'], 'description' => $input['description'] ?? null]),
            'departure.create' => $service->createDeparture($operation, $id, (string) $tour,
                CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $input['starts_at'], 'Pacific/Auckland'), CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $input['ends_at'], 'Pacific/Auckland'),
                $prices['capacity'] ?? null, $prices['tour_fee_amount'] ?? null, $prices['ticket_fee_amount'] ?? null, $prices['boat_ferry_amount'] ?? null),
            'departure.amend' => $service->amendCatalog($operation, SourceType::Departure, $id, $prices),
            'departure.publish' => $service->publishDeparture($operation, $id),
            'departure.cancel' => $service->cancelDeparture($operation, $id, $input['reason']),
            default => abort(404),
        };

        return redirect('/admin/'.(str_starts_with($action, 'tour.') ? 'tours/' : 'departures/').$id, 303)->with('application_status', 'completed');
    }

    private function page(Request $request): int
    {
        return (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']])['page'] ?? 1);
    }

    /** @return array<string,mixed> */
    private function snapshot(callable $read): array
    {
        return DB::transaction(function () use ($read): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read();
        });
    }
}
