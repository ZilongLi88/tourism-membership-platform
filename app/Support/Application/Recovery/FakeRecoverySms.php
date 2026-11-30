<?php

namespace App\Support\Application\Recovery;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** In-memory capture only: no inbox route, logging, queue, or disk secret storage. */
class FakeRecoverySms
{
    /** @var array<string, string> */
    private array $messages = [];

    public function available(): void
    {
        if (! app()->environment(['local', 'testing']) || ! config('recovery.enabled')
            || config('recovery.delivery') !== 'fake') {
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
