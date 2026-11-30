<?php

namespace App\Policies;

use App\Support\Application\AuthorizationBoundary;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\Request;

/** Action separation under the existing verified Admin capability, not new RBAC powers. */
final readonly class AdminMembershipPolicy
{
    public function __construct(private AuthorizationBoundary $authorization) {}

    public function viewMembership(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }

    public function manageManualVip(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }

    public function reevaluateMembership(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }

    public function importHistory(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }

    public function correctHistory(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }

    public function manageSettings(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }
}
