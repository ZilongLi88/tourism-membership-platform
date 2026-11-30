<?php

namespace App\Support\Application;

use App\Support\Services\ApplicationError;
use App\Support\Services\ServiceAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Policy building blocks, not global action permissions or an Admin bypass. */
final readonly class AuthorizationBoundary
{
    public function __construct(private PrincipalResolver $principals, private HttpOperationContext $context, private ServiceAccess $access) {}

    public function customerOwner(Request $request, string $customerId): Response
    {
        $principal = $this->principals->require($request);

        return $principal->type === PrincipalType::Customer && $principal->ownerId === $customerId
            ? Response::allow() : Response::denyAsNotFound();
    }

    public function adminCapability(Request $request): Response
    {
        $this->principals->require($request);
        try {
            $this->access->admin(DB::connection(), $this->context->actor($request));
        } catch (ApplicationError $error) {
            if ($error->reasonCode !== 'forbidden') {
                throw $error;
            }

            return Response::deny();
        }

        return Response::allow();
    }
}
