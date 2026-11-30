<?php

namespace App\Policies;

use App\Support\Application\AuthorizationBoundary;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\Request;

final readonly class AdminOperationalInboxPolicy
{
    public function __construct(private AuthorizationBoundary $authorization) {}

    public function view(Request $request): Response
    {
        return $this->authorization->adminCapability($request);
    }
}
