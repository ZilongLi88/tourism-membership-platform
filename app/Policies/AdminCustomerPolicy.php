<?php

namespace App\Policies;

use App\Support\Application\AuthorizationBoundary;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\Request;

/** Explicit read actions only: no before hook and no mutation capability. */
final readonly class AdminCustomerPolicy
{
    public function __construct(private AuthorizationBoundary $authorization) {}

    public function viewAny(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }

    public function view(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }

    public function viewHistory(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }
}
