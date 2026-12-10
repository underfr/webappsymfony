<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EmailControllerTest extends WebTestCase
{
    public function testEmailIsQueued(): void
    {
        $client = static::createClient();
        $client->request('GET', '/email');

        self::assertResponseIsSuccessful();
        self::assertQueuedEmailCount(1);
        self::assertEmailCount(0);

        $email = self::getMailerMessage();
        self::assertEmailHeaderSame($email, 'To', 'you@example.com');
        self::assertEmailHeaderSame($email, 'Subject', 'Time for Symfony Mailer!');
        self::assertEmailTextBodyContains($email, 'Sending emails is fun again!');
    }
}
