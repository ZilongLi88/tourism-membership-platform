<?php

namespace App\Support\Notifications;

use App\Support\Services\ApplicationError;
use Illuminate\Support\Facades\DB;
use Resend\Client;
use Throwable;

/** One request, no retries, no Customer lookup and no provider error details escape this boundary. */
final readonly class ResendNotificationTransport
{
    public function __construct(private Client $client, private ExternalEmailAuthority $authority, private string $from) {}

    public function send(RenderedEmail $message): ?ProcessingFailure
    {
        // Re-authorize before entering the SDK even for direct adapter invocation.
        $approved = $this->authority->authorize($message->authority->notificationId);
        if ($approved != $message->authority || (new NotificationRenderer)->render($approved) != $message || ! filter_var($this->from, FILTER_VALIDATE_EMAIL)) {
            throw new ApplicationError('notification_policy_disabled');
        }
        if (DB::connection()->transactionLevel() !== 0) {
            throw new \LogicException('External transport cannot run in a database transaction.');
        }
        try {
            $response = $this->client->emails->send(['from' => $this->from, 'to' => [$approved->recipient],
                'subject' => $message->subject, 'text' => $message->text, 'html' => $message->html],
                ['idempotency_key' => 'notification:'.$approved->notificationId]);

            return $response->id !== '' ? null : ProcessingFailure::ProcessingFailed;
        } catch (Throwable) {
            return ProcessingFailure::ProcessingFailed;
        }
    }
}
