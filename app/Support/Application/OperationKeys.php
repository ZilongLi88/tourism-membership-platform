<?php

namespace App\Support\Application;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Session-bound form intents; S0 remains the durable replay/conflict authority. */
final readonly class OperationKeys
{
    private const SESSION_KEY = 'application.operation_intents';

    public function __construct(private PrincipalResolver $principals) {}

    public function issue(Request $request, string $action, ?string $target = null): string
    {
        $binding = $this->binding($request, $action, $target);
        $key = (string) Str::uuid();
        $request->session()->put(self::SESSION_KEY.'.'.$key, $binding);

        return $key;
    }

    /** Returns a stable, namespaced S0 identity, not authority to perform the action. */
    public function validate(Request $request, string $action, ?string $target = null): string
    {
        $binding = $this->binding($request, $action, $target);
        $key = $request->input('operation_key');
        if (! is_string($key) || ! Str::isUuid($key)
            || $request->session()->get(self::SESSION_KEY.'.'.$key) !== $binding) {
            throw ValidationException::withMessages(['operation_key' => 'This form intent is unavailable. Reload the form before starting a new action.']);
        }

        // Validation never consumes the intent: double-submit and uncertain responses replay.
        return 'http:'.hash('sha256', $binding['account']."\0".$action."\0".($target ?? '')."\0".$key);
    }

    /** @return array{account: string, session: string, action: string, target: ?string} */
    private function binding(Request $request, string $action, ?string $target): array
    {
        $principal = $this->principals->require($request);
        if (! $request->hasSession() || trim($action) === '' || strlen($action) > 200) {
            throw new LogicException('Operation intents require a session and a server-defined action.');
        }

        return ['account' => $principal->accountId, 'session' => $request->session()->getId(),
            'action' => $action, 'target' => $target];
    }
}
