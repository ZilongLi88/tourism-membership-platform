<?php

namespace App\Console\Commands;

use App\Support\Application\Registration\LocalRegistrationOtpCapture;
use Illuminate\Console\Command;
use Throwable;

class RetrieveLocalRegistrationOtp extends Command
{
    protected $signature = 'local:registration-otp';

    protected $description = 'Interactively retrieve one allowlisted fictional registration OTP on a local terminal';

    protected function terminal(): bool
    {
        return defined('STDIN') && defined('STDOUT') && stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    public function handle(LocalRegistrationOtpCapture $capture): int
    {
        try {
            if (! $this->input->isInteractive() || ! $this->terminal() || ! $capture->enabled()) {
                $this->error('An attended local terminal and explicit capture configuration are required.');

                return self::FAILURE;
            }
            $phone = $this->ask('Allowlisted fictional test mobile number');
            if (! is_string($phone)) {
                return self::FAILURE;
            }
            $phone = $capture->destination($phone);
            $id = $capture->latest($phone);
            $this->line('Latest registration challenge: '.$id);
            $this->warn('The code will appear once in this terminal. Do not record, redirect, paste into chat, or share terminal output.');
            if (! $this->confirm('Authorize retrieval for this fictional registration challenge?', false)) {
                return self::FAILURE;
            }
            $confirmation = $this->ask('Type the displayed challenge UUID to confirm');
            if (! is_string($confirmation) || ! hash_equals($id, $confirmation)) {
                return self::FAILURE;
            }
            $code = $capture->retrieve($id, $phone, true);
            $this->line($code);
            unset($code);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Retrieval refused. Check local opt-in, allowlist and challenge validity.');

            return self::FAILURE;
        }
    }
}
