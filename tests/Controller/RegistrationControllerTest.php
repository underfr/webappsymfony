<?php

namespace App\Tests\Controller;

use App\Factory\UserFactory;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class RegistrationControllerTest extends WebTestCase
{
    // Crée puis vide la base app_test avant chaque test (la base de dev n'est jamais touchée)
    use Factories;
    use ResetDatabase;

    public function testWelcomeEmailIsSentAfterAccountCreation(): void
    {
        $this->register(static::createClient(), 'jane@example.com');

        self::assertResponseRedirects('/register');
        self::assertNotNull(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'jane@example.com']));

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailHeaderSame($email, 'To', 'Jane Doe <jane@example.com>');
        self::assertEmailHtmlBodyContains($email, 'Jane Doe');
        self::assertEmailHtmlBodyContains($email, 'jane@example.com');
        self::assertEmailHtmlBodyContains($email, 'href="http://localhost/"');
        // inline_css a bien recopié le CSS dans l'attribut style
        self::assertEmailHtmlBodyContains($email, 'style="');
    }

    public function testNoEmailWhenAccountAlreadyExists(): void
    {
        $client = static::createClient();
        UserFactory::createOne(['email' => 'jane@example.com']);

        $this->register($client, 'jane@example.com');

        self::assertResponseRedirects('/register');
        self::assertEmailCount(0);
    }

    private function register(KernelBrowser $client, string $email): void
    {
        $client->request('GET', '/register');
        $client->submitForm('S\'inscrire', [
            'registration_form[email]' => $email,
            'registration_form[plainPassword][first]' => 'Password-12345',
            'registration_form[plainPassword][second]' => 'Password-12345',
            'registration_form[firstname]' => 'Jane',
            'registration_form[lastname]' => 'Doe',
            'registration_form[agreeTerms]' => true,
        ]);
    }
}
