<?php

namespace App\Support\Application\Registration;

use App\Support\Authentication\PhoneNumber;
use App\Support\Authentication\ProofSecrets;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** No HTTP retrieval, logging, fixed codes or verification authority. */
class LocalRegistrationOtpCapture
{
    public function __construct(private LocalOtpChallenges $challenges, private ProofSecrets $secrets) {}

    public function enabled(): bool
    {
        return app()->environment('local') && config('registration.local_capture.enabled') === true
            && config('registration.enabled') === true && config('registration.delivery') === 'fake';
    }

    public function destination(string $phone): string
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Local OTP capture is unavailable.');
        }
        $number = PhoneNumber::parse($phone);
        $allowed = config('registration.local_capture.phones', []);
        if (! $number->supportsPhaseOneOtp || ! is_array($allowed) || ! in_array($number->e164, $allowed, true)) {
            throw new RuntimeException('Destination is not allowlisted.');
        }

        return $number->e164;
    }

    public function latest(string $phone): string
    {
        return $this->challenges->latest($this->destination($phone)) ?? throw new RuntimeException('No challenge.');
    }

    public function capture(string $id, string $phone, #[\SensitiveParameter] string $code): void
    {
        if (! $this->enabled()) {
            return;
        }
        // Non-allowlisted registrations retain the original in-memory-only behavior.
        if (! in_array($phone, (array) config('registration.local_capture.phones', []), true)) {
            return;
        }
        try {
            $phone = $this->destination($phone);
            $row = $this->challenges->active($id);
            if ($row === null || $row->phone_e164 !== $phone || ! $this->matches($row, $code)) {
                throw new RuntimeException;
            }
            $expires = min(CarbonImmutable::parse($row->expires_at, 'UTC')->timestamp, now()->timestamp + 300);
            $payload = Crypt::encryptString(json_encode(['challenge' => $id, 'expires' => $expires, 'code' => $code], JSON_THROW_ON_ERROR));
            $path = $this->path($id);
            $this->purgeExpired();
            // Create privately from the first byte; refuse existing files and symlinks.
            $mask = umask(0077);
            try {
                $handle = fopen($path, 'x');
            } finally {
                umask($mask);
            }
            if ($handle === false) {
                throw new RuntimeException;
            }
            try {
                if (fwrite($handle, $payload) !== strlen($payload)) {
                    throw new RuntimeException;
                }
            } finally {
                fclose($handle);
            }
        } catch (Throwable) {
            // Never retain a previous exception that could carry code/ciphertext arguments.
            throw new RuntimeException('Local OTP capture failed.');
        }
    }

    /** Terminal command only; authorization is mandatory even for direct callers. */
    public function retrieve(string $id, string $phone, bool $authorized): string
    {
        if (! $authorized) {
            throw new RuntimeException('Authorization required.');
        }
        try {
            $phone = $this->destination($phone);
            $path = $this->path($id);
            $this->purgeExpired();
            if (! is_file($path) || is_link($path) || (fileperms($path) & 0777) !== 0600) {
                throw new RuntimeException;
            }
            $handle = fopen($path, 'r');
            if ($handle === false) {
                throw new RuntimeException;
            }
            try {
                if (! flock($handle, LOCK_EX | LOCK_NB)) {
                    throw new RuntimeException;
                }
                $data = json_decode(Crypt::decryptString(stream_get_contents($handle)), true, 512, JSON_THROW_ON_ERROR);
                $row = $this->challenges->active($id);
                if (! is_array($data) || ($data['challenge'] ?? null) !== $id || ! is_int($data['expires'] ?? null)
                    || $data['expires'] <= now()->timestamp || ! is_string($data['code'] ?? null)
                    || $row === null || $row->phone_e164 !== $phone || ! $this->matches($row, $data['code'])) {
                    throw new RuntimeException;
                }
                // One terminal retrieval. This does not consume or verify the database proof.
                if (! unlink($path)) {
                    throw new RuntimeException;
                }

                return $data['code'];
            } finally {
                fclose($handle);
            }
        } catch (Throwable) {
            throw new RuntimeException('No retrievable local OTP capture.');
        }
    }

    private function matches(\stdClass $row, #[\SensitiveParameter] string $code): bool
    {
        return $this->secrets->matches($code, $row->code_mac, $row->id, 'registration', $row->phone_e164, $row->context_digest);
    }

    private function path(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException;
        }
        $directory = storage_path('app/private/local-registration-otp');
        // Reject symlinked ancestors, including storage itself.
        for ($parent = $directory; $parent !== dirname($parent); $parent = dirname($parent)) {
            if (is_link($parent)) {
                throw new RuntimeException;
            }
        }
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException;
        }
        if ((fileperms($directory) & 0777) !== 0700) {
            throw new RuntimeException;
        }

        return $directory.'/'.$id.'.capture';
    }

    private function purgeExpired(): void
    {
        foreach (glob(storage_path('app/private/local-registration-otp/*.capture')) ?: [] as $file) {
            if (is_link($file) || ! is_file($file)) {
                continue;
            }
            try {
                $data = json_decode(Crypt::decryptString(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($data) || ! is_int($data['expires'] ?? null) || $data['expires'] <= now()->timestamp) {
                    unlink($file);
                }
            } catch (Throwable) {
                // Unreadable/corrupt captures are never usable; do not log their contents.
            }
        }
    }
}
