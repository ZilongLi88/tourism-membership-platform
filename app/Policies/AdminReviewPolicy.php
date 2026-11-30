<?php

namespace App\Policies;

use App\Support\Application\AuthorizationBoundary;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\Request;

final readonly class AdminReviewPolicy
{
    public function __construct(private AuthorizationBoundary $authorization) {}

    public function issueEnrollment(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }

    public function authorizeRecovery(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }
}
