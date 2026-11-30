<?php

namespace App\Providers;

use App\Models\AuthAccount;
use App\Support\Application\Recovery\FakeRecoverySms;
use App\Support\Application\Registration\FakeRegistrationSms;
use App\Support\Authentication\OperatorPasswordProvider;
use App\Support\Authentication\ProofConsumption;
use App\Support\Authentication\ProofSecrets;
use App\Support\Notifications\DisabledCustomerEmail;
use App\Support\Notifications\ExternalEmailAuthority;
use App\Support\Notifications\NotificationLifecycle;
use App\Support\Notifications\ProcessingLifecycle;
use App\Support\Notifications\ResendNotificationTransport;
use App\Support\Referrals\ReferralActivation;
use App\Support\Referrals\ReferralSunAuthority;
use App\Support\Runtime\SafeConsoleHandler;
use App\Support\Runtime\SafeFailedJobs;
use App\Support\Runtime\SafeWorkCommand;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SystemClock;
use App\Support\Suns\SunAuthority;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Resend\Transporters\HttpTransporter;
use Resend\ValueObjects\ApiKey;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ExceptionHandler::class, SafeConsoleHandler::class);
        $this->app->extend(WorkCommand::class, fn ($command, $app) => new SafeWorkCommand($app['queue.worker'], $app['cache.store']));
        $this->app->extend('queue.failer', function ($provider, $app) {
            if (config('queue.failed.driver') !== 'database-uuids') {
                return $provider;
            }

            return new SafeFailedJobs($app['db'], config('queue.failed.database'), config('queue.failed.table'));
        });
        $this->app->singleton(FakeRegistrationSms::class);
        $this->app->singleton(FakeRecoverySms::class);
        $this->app->bind(ProofSecrets::class, fn () => new ProofSecrets((string) config('authentication-proofs.key')));
        $this->app->bind(Clock::class, SystemClock::class);
        $this->app->bind(ExternalEmailAuthority::class, DisabledCustomerEmail::class);
        $this->app->bind(ProcessingLifecycle::class, NotificationLifecycle::class);
        $this->app->bind(ResendNotificationTransport::class, function () {
            $key = config('services.resend.key');
            $from = config('mail.from.address');
            if (! is_string($key) || $key === '' || ! is_string($from)) {
                throw new ApplicationError('notification_transport_unconfigured');
            }
            $http = new Client(['timeout' => 10, 'connect_timeout' => 5]);
            $transporter = new HttpTransporter($http,
                BaseUri::from('api.resend.com'),
                Headers::withAuthorization(ApiKey::from($key)));

            return new ResendNotificationTransport(new \Resend\Client($transporter),
                $this->app->make(ExternalEmailAuthority::class), $from);
        });
        $this->app->bind(ProofConsumption::class, function () {
            $key = config('authentication-proofs.key');
            $keyId = config('authentication-proofs.key_id');
            if (! is_string($key) || ! is_string($keyId) || trim($keyId) === '') {
                throw new \LogicException('Authentication proof key and key identifier must be provisioned.');
            }

            return new ProofConsumption(DB::connection(), new ProofSecrets($key), $keyId);
        });
        $this->app->bind(ReferralActivation::class, fn () => new ReferralActivation(
            is_bool(config('referrals.enabled')) ? config('referrals.enabled') : null,
            config('referrals.activation_date') === null ? null : BusinessDate::parse(config('referrals.activation_date')),
            config('referrals.approval_reference'),
        ));
        $this->app->bind(SunAuthority::class, ReferralSunAuthority::class);
        $this->app->bind(ServiceEvidence::class, fn () => new ServiceEvidence(
            DB::connection(), $this->app->make(AuditWriter::class),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        Auth::provider('operator_passwords', fn ($app) => new OperatorPasswordProvider($app['hash'], AuthAccount::class));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
