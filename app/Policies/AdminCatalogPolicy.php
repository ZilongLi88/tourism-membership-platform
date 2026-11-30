<?php

namespace App\Policies;

use App\Support\Application\AuthorizationBoundary;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\Request;

/** Action allowlist under the existing enabled Operator/Admin capability. */
final readonly class AdminCatalogPolicy
{
    public function __construct(private AuthorizationBoundary $authorization) {}

    public function authorize(Request $request, string $action): Response
    {
        return in_array($action, ['view', 'tour.create', 'tour.amend', 'departure.create', 'departure.amend', 'departure.publish', 'departure.cancel'], true)
            ? $this->authorization->adminCapability($request) : Response::deny();
    }
}
