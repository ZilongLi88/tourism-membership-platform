<?php

namespace App\Http\Requests;

use App\Support\Application\HttpOperationContext;
use App\Support\Application\OperationKeys;
use App\Support\Application\Principal;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\SensitiveInput;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use LogicException;

/** Transport only. Each concrete action must explicitly define rules and authorization. */
abstract class ApplicationRequest extends FormRequest
{
    abstract public function authorize(): bool|Response;

    /** @return array<string, mixed> */
    abstract public function rules(): array;

    public function principal(): Principal
    {
        return app(PrincipalResolver::class)->require($this);
    }

    public function operationIdentity(string $action, ?string $target = null): string
    {
        return app(OperationKeys::class)->validate($this, $action, $target);
    }

    public function operationContext(string $action, ?string $target, string $version, JsonObject $safeCommand): OperationContext
    {
        return app(HttpOperationContext::class)->make($this, $action, $target, $version, $safeCommand);
    }

    /** Trim selected transport text only; never credentials or domain identity normalization. */
    protected function trimText(string $field): void
    {
        if (in_array($field, SensitiveInput::FIELDS, true)) {
            throw new LogicException('Secret fields must not be normalized by generic text helpers.');
        }
        $value = $this->input($field);
        if (is_string($value)) {
            $this->merge([$field => trim($value)]);
        }
    }

    /**
     * Explicit field projection, not an Eloquent persistence payload.
     *
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function payload(array $fields): array
    {
        return $this->safe()->only($fields);
    }

    final public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $allowed = [...array_keys($validator->getRules()), '_token', '_method'];
            foreach ($this->dotInputKeys($this->all()) as $field) {
                if (! $this->isKnownField($field, $allowed)) {
                    $validator->errors()->add('_form', 'Unexpected input is not accepted.');
                    break;
                }
            }
        });
    }
}
