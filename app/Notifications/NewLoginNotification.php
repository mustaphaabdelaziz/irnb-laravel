<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewLoginNotification extends Notification
{
    public function __construct(
        public readonly string $device,
        public readonly ?string $ip,
        public readonly string $when,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('two_factor.mail.login_subject', ['app' => config('app.name')]))
            ->view('mail.new-login', [
                'name' => $notifiable->name,
                'device' => $this->device,
                'ip' => $this->ip ?? '-',
                'when' => $this->when,
            ]);
    }
}
