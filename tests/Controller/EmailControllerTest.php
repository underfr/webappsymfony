<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EmailControllerTest extends WebTestCase
{
    public function testEmailIsSentSynchronously(): void
    {
        $client = static::createClient();
        $client->request('GET', '/email');

        self::assertResponseIsSuccessful();
        // Routé sur "sync" : l'email est réellement envoyé pendant la requête (en "async" ce serait 0).
        self::assertEmailCount(1);

        $email = self::getMailerMessage();
        self::assertEmailHeaderSame($email, 'To', 'you@example.com');
        self::assertEmailHeaderSame($email, 'Subject', 'Time for Symfony Mailer!');
        self::assertEmailTextBodyContains($email, 'Sending emails is fun again!');
    }
}
