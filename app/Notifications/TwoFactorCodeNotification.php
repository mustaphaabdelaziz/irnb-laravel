<?php

namespace App\Notifications;

use App\Services\TwoFactor\EmailCodeService;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TwoFactorCodeNotification extends Notification
{
    public function __construct(public readonly string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('two_factor.mail.code_subject', ['app' => config('app.name')]))
            ->view('mail.two-factor-code', [
                'code' => $this->code,
                'minutes' => EmailCodeService::TTL_MINUTES,
                'name' => $notifiable->name,
            ]);
    }
}
