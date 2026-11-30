<?php

namespace App\Support\Application;

use Illuminate\Http\Request;

final readonly class InertiaFoundation
{
    public function __construct(private PrincipalResolver $principals) {}

    /** @return array{authenticated: bool, principal: array{type: string, portal: string}|null} */
    public function auth(Request $request): array
    {
        // Preserve the deliberately stateless, pre-schema starter preview.
        $principal = $request->hasSession() ? $this->principals->resolve($request) : null;

        return ['authenticated' => $principal !== null, 'principal' => $principal === null ? null : [
            'type' => $principal->type->value, 'portal' => $principal->portal(),
        ]];
    }

    /** @return array{kind: string, message: string}|null */
    public function status(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        // Only server-defined generic statuses; never echo arbitrary session message payloads.
        return match ($request->session()->get('application_status')) {
            'completed' => ['kind' => 'success', 'message' => '操作已完成。'],
            'information' => ['kind' => 'info', 'message' => '页面信息已更新。'],
            'attention' => ['kind' => 'warning', 'message' => '请检查页面提示。'],
            'failed' => ['kind' => 'error', 'message' => '操作未完成，请检查页面提示。'],
            default => null,
        };
    }
}
