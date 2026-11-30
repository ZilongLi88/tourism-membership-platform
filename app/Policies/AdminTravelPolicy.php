<?php

namespace App\Policies;

use App\Support\Application\AuthorizationBoundary;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\Request;

final readonly class AdminTravelPolicy
{
    public function __construct(private AuthorizationBoundary $authorization) {}

    public function authorize(Request $request, string $action): Response
    {
        return in_array($action, ['view', 'start', 'attendance', 'settle', 'finalize', 'correct'], true)
            ? $this->authorization->adminCapability($request) : Response::deny();
    }
}
