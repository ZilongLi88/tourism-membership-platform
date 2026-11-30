<?php

namespace App\Support\Notifications;

use App\Support\Services\ApplicationError;
use Illuminate\Support\Str;

/** No templates/categories or recipient decisions: format explicitly authorized content only. */
final class NotificationRenderer
{
    public function render(AuthorizedEmail $input): RenderedEmail
    {
        if (! Str::isUuid($input->notificationId) || trim($input->authorizationReference) === ''
            || ! filter_var($input->recipient, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $input->recipient.$input->subject)
            || trim($input->subject) === '' || strlen($input->subject) > 998 || trim($input->text) === '' || strlen($input->text) > 65536) {
            throw new ApplicationError('notification_invalid_authorized_content');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $input->text);

        return new RenderedEmail($input, trim($input->subject), $text, '<div>'.nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')).'</div>');
    }
}
