<?php

namespace App\Service;

use App\Entity\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

class EmailService
{
    private const SENDER = 'noreply@book-library.local';

    public function __construct(
        private readonly MailerInterface $mailer,
    ) {}

    public function sendEmail(User $user): void
    {
        $email = new TemplatedEmail()
            ->from(new Address(self::SENDER, 'Book Library'))
            ->to(new Address($user->getEmail(), $user->getFirstname() . ' ' . $user->getLastname()))
            ->subject('Bienvenue sur Book Library')
            ->htmlTemplate('email/registration.html.twig')
            ->context([
                'firstname' => $user->getFirstname(),
                'lastname' => $user->getLastname(),
                'userEmail' => $user->getEmail(),
            ]);

        $this->mailer->send($email);
    }

    public function sendResetPasswordEmail(User $user, string $resetUrl): void
    {
        $email = new TemplatedEmail()
            ->from(new Address(self::SENDER, 'Book Library'))
            ->to($user->getEmail())
            ->subject('Réinitialisation de votre mot de passe')
            ->htmlTemplate('email/reset_password.html.twig')
            ->context([
                'expediteur' => self::SENDER,
                'destinataire' => $user->getEmail(),
                'resetUrl' => $resetUrl,
            ]);

        $this->mailer->send($email);
    }
}
