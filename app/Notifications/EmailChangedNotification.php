<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The mail to the old address of an account once a new one is taken over (WEBU-54): whoever did not do it learns of it.
 */
final class EmailChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $email)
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
            ->subject(__('mail.email_changed.subject'))
            ->greeting(__('mail.layout.hello'))
            ->line(__('mail.email_changed.intro', ['email' => $this->email]))
            ->line(__('mail.email_changed.outro'));
    }
}
