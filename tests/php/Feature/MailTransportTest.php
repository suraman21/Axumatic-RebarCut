<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\Otp\OtpService;
use App\Notifications\OtpNotification;
use Symfony\Component\Mime\Email;

final class MailTransportTest extends TestCase
{
    public function test_otp_notification_is_rendered_through_the_array_mail_transport(): void
    {
        $user = $this->makeUser(['email' => 'mail@example.com']);
        $user->notify(new OtpNotification('123456', OtpService::SIGNUP));

        $transport = $this->app->make('mail.manager')->mailer('array')->getSymfonyTransport();
        $messages = $transport->messages();
        $this->assertCount(1, $messages);
        $message = $messages->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);
        $this->assertSame('mail@example.com', $message->getTo()[0]->getAddress());
        $body = (string) $message->getTextBody().(string) $message->getHtmlBody();
        $this->assertStringContainsString('123456', $body);
        $this->assertStringContainsString('not an additional login factor', $body);
    }
}
