<?php

namespace App\Support\Application;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class IntendedDestination
{
    public function __construct(private Router $router) {}

    /**
     * Later login actions supply a server-owned list of destination route names.
     * This checks redirect shape/portal only; destination Policies still authorize resources.
     *
     * @param  list<string>  $allowedRoutes
     */
    public function accept(string $candidate, Principal $principal, array $allowedRoutes): ?string
    {
        $path = $this->localPath($candidate);
        if ($path === null || ! $this->samePortal($path, $principal->portal())) {
            return null;
        }
        $name = $this->getRouteName($candidate);

        return $name !== null && in_array($name, $allowedRoutes, true) ? $candidate : null;
    }

    /** For form-error redirects only; no arbitrary Referer or exception redirect URL. */
    public function formReturn(Request $request): ?string
    {
        $previous = $request->session()->previousUrl();
        if (! is_string($previous)) {
            return null;
        }
        // Laravel stores its own previous GET as absolute. Accept only this exact origin.
        $origin = $request->getSchemeAndHttpHost();
        if (str_starts_with($previous, $origin.'/')) {
            $previous = substr($previous, strlen($origin));
        }
        $path = $this->localPath($previous);
        $portal = $request->is('admin', 'admin/*') ? 'admin' : ($request->is('member', 'member/*') ? 'member' : 'public');
        if ($path === null || ! $this->samePortal($path, $portal) || $this->getRouteName($previous) === null) {
            return null;
        }

        return $path;
    }

    private function localPath(string $candidate): ?string
    {
        // Reject ambiguous decoding, protocol-relative, fragments and path traversal.
        if (! str_starts_with($candidate, '/') || str_starts_with($candidate, '//')
            || preg_match('/[\\\\\x00-\x20\x7f#]/', $candidate)) {
            return null;
        }
        $path = explode('?', $candidate, 2)[0];
        if (str_contains($path, '%') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            return null;
        }

        return $path;
    }

    private function samePortal(string $path, string $portal): bool
    {
        $admin = $path === '/admin' || str_starts_with($path, '/admin/');
        $member = $path === '/member' || str_starts_with($path, '/member/');

        return (! $admin || $portal === 'admin') && (! $member || $portal === 'member');
    }

    private function getRouteName(string $path): ?string
    {
        try {
            return $this->router->getRoutes()->match(Request::create($path, 'GET'))->getName();
        } catch (HttpExceptionInterface) {
            return null;
        }
    }
}
