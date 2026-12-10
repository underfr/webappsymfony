<?php

namespace App\Service;

use App\Entity\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

class EmailService
{
    public function __construct(
        private readonly MailerInterface $mailer,
    ) {}

    public function sendEmail(User $user): void
    {
        $email = new TemplatedEmail()
            ->from(new Address('noreply@book-library.local', 'Book Library'))
            ->to(new Address($user->getEmail(), $user->getFirstname() . ' ' . $user->getLastname()))
            ->subject('Bienvenue sur Book Library')
            ->htmlTemplate('email/registration.html.twig')
            ->context(['user' => $user]);

        $this->mailer->send($email);
    }
}
