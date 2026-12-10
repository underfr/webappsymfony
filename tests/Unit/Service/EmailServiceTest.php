<?php

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Service\EmailService;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;

class EmailServiceTest extends TestCase
{
    public function testResetPasswordEmailIsBuiltAndSent(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())
            ->method('send')
            ->with(self::callback(static function ($message): bool {
                return $message instanceof TemplatedEmail
                    && $message->getTo()[0]->getAddress() === 'reader@example.test'
                    && $message->getSubject() === 'Réinitialisation de votre mot de passe'
                    && $message->getHtmlTemplate() === 'email/reset_password.html.twig'
                    && $message->getContext()['resetUrl'] === 'https://library.example.test/reset-password/link/fake-token'
                    // contexte sérialisable : aucune entité ni objet
                    && array_filter($message->getContext(), 'is_object') === [];
            }));

        new EmailService($mailer)->sendResetPasswordEmail(
            new User()->setEmail('reader@example.test'),
            'https://library.example.test/reset-password/link/fake-token',
        );
    }

    public function testMailerFailureIsNotMasked(): void
    {
        $mailer = $this->createStub(MailerInterface::class);
        $mailer->method('send')->willThrowException(new TransportException('SMTP indisponible'));

        $this->expectException(TransportException::class);

        new EmailService($mailer)->sendResetPasswordEmail(
            new User()->setEmail('reader@example.test'),
            'https://library.example.test/reset-password/link/fake-token',
        );
    }
}
