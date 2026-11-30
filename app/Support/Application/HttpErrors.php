<?php

namespace App\Support\Application;

use App\Support\Application\Registration\RegistrationPassword;
use App\Support\Application\Registration\RegistrationValidation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\ResponseFactory;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/** HTTP adapter only. No domain mutations, retries, raw request capture or provider calls. */
final readonly class HttpErrors
{
    public function __construct(private ErrorOutcomes $outcomes, private IntendedDestination $destinations) {}

    public function render(Throwable $error, Request $request): Response
    {
        $outcome = $this->outcomes->from($error);
        $registrationValidation = $error instanceof ValidationException && $request->isMethod('POST') && in_array($request->path(), ['register', 'register/complete'], true);
        if ($registrationValidation) {
            $outcome = new ApplicationOutcome('validation_failed', RegistrationValidation::message('summary', RegistrationValidation::locale($request)), 422);
        }
        $id = $request->attributes->get('_application_request_id');
        $fields = $error instanceof ValidationException ? $this->validationFields($error) : [];
        if ($registrationValidation) {
            $fields = $request->path() === 'register/complete'
                ? RegistrationPassword::fields($error, RegistrationValidation::locale($request))
                : RegistrationValidation::fields($error, RegistrationValidation::locale($request));
        }
        $json = ! $request->headers->has('X-Inertia') && ($request->expectsJson() || $request->is('api/*'));

        if ($json) {
            $data = ['error' => $outcome->data(), 'request_id' => $id];
            if ($error instanceof ValidationException) {
                // Keep Laravel's conventional validation envelope for existing clients/tests.
                $data['message'] = $outcome->message;
                $data['errors'] = $fields;
            }
            $response = response()->json($data, $outcome->status);
        } elseif ($outcome->status === 401) {
            if ($request->hasSession() && $request->isMethod('GET')) {
                // No query/credential data in intended destinations; later login validates its allowlist.
                $request->session()->put('url.intended', $request->getPathInfo());
            }
            $response = redirect()->to($request->is('admin', 'admin/*') ? '/admin/login' : '/login');
        } elseif (! $request->isMethod('GET') && ! $request->isMethod('HEAD') && $request->hasSession()
            && in_array($outcome->status, [409, 422, 503], true)
            && ($destination = $registrationValidation ? '/register' : $this->destinations->formReturn($request)) !== null) {
            $bag = $error instanceof ValidationException ? $error->errorBag : 'default';
            $bag = preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]{0,63}\z/D', $bag) === 1 ? $bag : 'default';
            if ($registrationValidation) {
                $destination .= '?locale='.RegistrationValidation::locale($request);
            }
            $response = redirect()->to($destination, 303)
                ->withErrors($fields ?: ['_form' => $outcome->message], $bag)
                ->with('application_error', [...$outcome->data(), 'request_id' => $id]);
            // Inertia retains form state. Never flash arbitrary submitted values or keys.
        } else {
            // Isolated props avoid rerunning a failed identity/query closure while rendering an error.
            $response = (new ResponseFactory)->render('application-error', [
                'outcome' => [...$outcome->data(), 'request_id' => $id],
            ])->toResponse($request)->setStatusCode($outcome->status);
        }
        if ($error instanceof TooManyRequestsHttpException) {
            $retry = $error->getHeaders()['Retry-After'] ?? null;
            if (is_scalar($retry) && preg_match('/\A[0-9]{1,8}\z/D', (string) $retry)) {
                $response->headers->set('Retry-After', (string) $retry);
            }
        }
        $response->headers->set('X-Request-ID', $id);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** Return false only for HTTP reports to prevent Laravel logging the raw Throwable. */
    public function report(Throwable $error, Request $request): ?bool
    {
        if (! $request->attributes->has('_application_request_id')) {
            return null; // Preserve existing console/job reporting.
        }
        $outcome = $this->outcomes->from($error);
        $context = ['request_id' => $request->attributes->get('_application_request_id'),
            'category' => $outcome->code, 'exception_type' => $error::class,
            'file' => basename($error->getFile()), 'line' => $error->getLine()];
        if (app()->environment('local') && config('app.debug')) {
            // Existing Laravel logging, never trace arguments, request data or raw messages.
            $context['trace'] = array_map(static fn (array $frame): array => array_intersect_key($frame,
                array_flip(['file', 'line', 'class', 'function'])), $error->getTrace());
        }
        Log::log($outcome->status >= 500 ? 'error' : 'notice', 'Application request failed.', $context);

        return false;
    }

    /** @return array<string, list<string>> */
    private function validationFields(ValidationException $error): array
    {
        $fields = [];
        $failed = $error->validator->failed();
        foreach ($error->errors() as $field => $messages) {
            $rules = $failed[$field] ?? [];
            $message = match (true) {
                isset($rules['Required']) => 'This field is required.',
                isset($rules['String']) => 'Enter a text value.',
                isset($rules['Uuid']) => 'Enter a valid identifier.',
                isset($rules['Boolean']) => 'Choose a valid option.',
                default => 'Please check this field.',
            };
            $fields[SensitiveInput::fieldName($field)] = [$message];
        }

        return $fields;
    }
}
