<?php

namespace App\Support\Application\Registration;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** In-memory capture only: no inbox route, logging, queue, or disk secret storage. */
class FakeRegistrationSms
{
    /** @var array<string, string> */
    private array $messages = [];

    public function available(): void
    {
        if (! app()->environment(['local', 'testing']) || ! config('registration.enabled')
            || config('registration.delivery') !== 'fake') {
            throw new ServiceUnavailableHttpException;
        }
    }

    public function send(string $phone, #[\SensitiveParameter] string $code): void
    {
        $this->available();
        $this->messages[$phone] = $code;
    }

    /** Test/developer-process seam only; never expose via HTTP. */
    public function captured(string $phone): ?string
    {
        $this->available();

        return $this->messages[$phone] ?? null;
    }
}
