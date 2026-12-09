<?php

namespace App\Notifications;

use App\Support\EmailChangeLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The mail to a new address of an account with the link that takes it over (WEBU-54), in the language of the person.
 * The link is made before (behind APP_URL) and travels encrypted.
 */
final class ConfirmEmailChangeNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(#[\SensitiveParameter] private readonly string $link)
    {
        $this->onQueue('mail')->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('mail.email_change.subject'))
            ->greeting(__('mail.layout.hello'))
            ->line(__('mail.email_change.intro'))
            ->action(__('mail.email_change.action'), $this->link)
            ->line(__('mail.email_change.expiry', ['minutes' => EmailChangeLinks::VALID_MINUTES]))
            ->line(__('mail.email_change.outro'));
    }
}
