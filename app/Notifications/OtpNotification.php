<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Auth\Otp\OtpService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class OtpNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly string $purpose,
    ) {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reset = $this->purpose === OtpService::PASSWORD_RESET;
        $subject = $reset ? 'Your Axumatic RebarCut password reset code' : 'Verify your Axumatic RebarCut email';

        return (new MailMessage)
            ->subject($subject)
            ->line('Your six-digit code is: '.$this->code)
            ->line('This code expires in '.config('auth.otp.ttl_minutes', 10).' minutes.')
            ->line($reset
                ? 'Use it to choose a new password. It cannot be used to sign in.'
                : 'Use it to verify this email address. It is not an additional login factor.')
            ->line('If you did not request this code, you can ignore this message.');
    }
}
