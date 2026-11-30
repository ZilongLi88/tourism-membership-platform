<?php

namespace App\Support\Application;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final readonly class ScopedBindings
{
    public function __construct(private PrincipalResolver $principals) {}

    /**
     * Caller supplies an authorized query (including parent scope for nested resources).
     * No unscoped query/default Admin branch is available. Future Policies still decide action access.
     *
     * @template T of Model
     *
     * @param  Closure(Principal): Builder<T>  $authorizedScope
     * @return T
     */
    public function resolve(Request $request, string $id, Closure $authorizedScope): Model
    {
        $principal = $this->principals->require($request);
        abort_unless(Str::isUuid($id), 404);

        return $authorizedScope($principal)->whereKey($id)->firstOrFail();
    }
}
