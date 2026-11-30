<?php

namespace App\Policies;

use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\Request;

final readonly class MemberActivityPolicy
{
    public function __construct(private PrincipalResolver $principals) {}

    public function confirm(Request $request): Response
    {
        return $this->principals->require($request)->type === PrincipalType::Customer ? Response::allow() : Response::deny();
    }
}
