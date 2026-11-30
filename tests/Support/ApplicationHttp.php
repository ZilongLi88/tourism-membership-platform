<?php

namespace Tests\Support;

use App\Http\Requests\ApplicationRequest;
use App\Support\Services\JsonObject;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ApplicationHttp
{
    public static function keepSession(TestCase $test, TestResponse $response): void
    {
        $test->withCredentials()->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
    }

    public static function outcome(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status)->assertJsonPath('error.code', $code)
            ->assertJsonStructure(['request_id', 'error' => ['code', 'message', 'status', 'retryable']]);
        expect($response->getContent())->not->toContain('canary-secret', 'SQLSTATE', 'stack trace');
    }

    public static function hidden(TestResponse $existing, TestResponse $absent): void
    {
        self::outcome($existing, 404, 'not_found');
        self::outcome($absent, 404, 'not_found');
        expect($existing->json('error'))->toBe($absent->json('error'));
    }
}

/** Test-only concrete request: no application route or business workflow uses this. */
final class FoundationCommandRequest extends ApplicationRequest
{
    public function authorize(): bool|Response
    {
        return Gate::inspect('foundation.submit');
    }

    public function rules(): array
    {
        return ['operation_key' => ['required', 'string', 'uuid'], 'title' => ['required', 'string', 'max:30'],
            'flag' => ['required', 'boolean'], 'password' => ['sometimes', 'string'], 'options' => ['sometimes', 'array'], 'options.label' => ['sometimes', 'string']];
    }

    protected function prepareForValidation(): void
    {
        $this->trimText('title');
    }

    public function result(): array
    {
        $context = $this->operationContext('foundation.submit', null, 'a0-b', new JsonObject((object) $this->payload(['title', 'flag'])));

        return ['input' => $this->payload(['title', 'flag']), 'operation' => $context->operationKey,
            'same_identity' => $context->operationKey === $this->operationIdentity('foundation.submit'),
            'account' => $context->actor->initiatingAccountId];
    }
}
