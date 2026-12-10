<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use App\Service\PasswordResetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class PasswordResetControllerTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private const EMAIL = 'reader@example.test';
    private const OLD_PASSWORD = 'FixturePassword-12345';
    private const NEW_PASSWORD = 'Nouveau-Mot-De-Passe-2026';

    public function testUnknownEmailGetsTheSameConfirmationWithoutEmail(): void
    {
        $client = $this->createClientWithoutReboot();

        $this->requestReset($client, 'nobody@example.test');

        self::assertResponseRedirects('/forgot-password/sent');
        self::assertCount(0, $this->queuedEmails());
    }

    public function testKnownEmailQueuesAnAbsoluteResetLink(): void
    {
        $client = $this->createClientWithoutReboot();
        UserFactory::createOne(['email' => self::EMAIL]);

        $this->requestReset($client, self::EMAIL);

        self::assertResponseRedirects('/forgot-password/sent');
        $emails = $this->queuedEmails();
        self::assertCount(1, $emails);
        self::assertSame(self::EMAIL, $emails[0]->getTo()[0]->getAddress());
        self::assertStringStartsWith('http://localhost/reset-password/link/', $emails[0]->getContext()['resetUrl']);
        self::assertEmailHtmlBodyContains(self::getMailerMessage(), 'href="http://localhost/reset-password/link/');

        $requests = static::getContainer()->get(ResetPasswordRequestRepository::class)->findAll();
        self::assertCount(1, $requests);
        self::assertStringNotContainsString($requests[0]->getHashedToken(), $emails[0]->getContext()['resetUrl']);
    }

    public function testSecondRequestIsThrottledSilently(): void
    {
        $client = $this->createClientWithoutReboot();
        UserFactory::createOne(['email' => self::EMAIL]);

        $this->requestReset($client, self::EMAIL);
        self::assertCount(1, $this->queuedEmails());

        $this->requestReset($client, self::EMAIL);
        self::assertResponseRedirects('/forgot-password/sent');
        self::assertCount(0, $this->queuedEmails());
    }

    public function testInfrastructureFailureGetsTheSameConfirmation(): void
    {
        $client = $this->createClientWithoutReboot();
        $service = $this->createStub(PasswordResetService::class);
        $service->method('requestReset')->willThrowException(new \RuntimeException('SMTP down'));
        static::getContainer()->set(PasswordResetService::class, $service);

        $this->requestReset($client, self::EMAIL);

        self::assertResponseRedirects('/forgot-password/sent');
    }

    public function testInvalidEmailRedisplaysTheForm(): void
    {
        $client = $this->createClientWithoutReboot();

        $this->requestReset($client, 'pas-un-email');

        self::assertResponseIsUnprocessable();
        self::assertSelectorExists('#forgot_password_email[aria-invalid="true"]');
        self::assertSelectorExists('input[name="forgot_password[_token]"]');
        self::assertCount(0, $this->queuedEmails());
    }

    public function testLinkMovesTheTokenToSessionAndRedirectsWithoutIt(): void
    {
        $client = $this->createClientWithoutReboot();

        $client->request('GET', '/reset-password/link/abc123');

        self::assertResponseRedirects('/reset-password');
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('abc123', $client->getRequest()->getSession()->get('password_reset_token'));
    }

    public function testFullResetFlowThenTheLinkCannotBeReused(): void
    {
        $client = $this->createClientWithoutReboot();
        UserFactory::createOne(['email' => self::EMAIL]);
        $this->requestReset($client, self::EMAIL);
        $link = $this->lastResetLink();

        $client->request('GET', $link);
        self::assertResponseRedirects('/reset-password');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="reset_password[plainPassword][first]"]');
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        self::assertTrue($this->passwordIsValid(self::OLD_PASSWORD));
        self::assertSame(1, $this->requestCount());

        $this->submitNewPassword($client, self::NEW_PASSWORD, self::NEW_PASSWORD);

        self::assertResponseRedirects('/login');
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        $client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'Votre mot de passe a été modifié');
        self::assertFalse($this->passwordIsValid(self::OLD_PASSWORD));
        self::assertTrue($this->passwordIsValid(self::NEW_PASSWORD));
        self::assertSame(0, $this->requestCount());

        $client->request('GET', $link);
        $client->followRedirect();
        self::assertResponseRedirects('/forgot-password');
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Lien invalide ou expiré.');
    }

    public function testLoginAcceptsOnlyTheNewPassword(): void
    {
        $client = $this->createClientWithoutReboot();
        UserFactory::createOne(['email' => self::EMAIL]);
        $this->requestReset($client, self::EMAIL);
        $client->request('GET', $this->lastResetLink());
        $client->followRedirect();
        $this->submitNewPassword($client, self::NEW_PASSWORD, self::NEW_PASSWORD);

        $this->login($client, self::OLD_PASSWORD);
        self::assertResponseRedirects('/login');

        $this->login($client, self::NEW_PASSWORD);
        self::assertResponseRedirects('/');
    }

    public function testMismatchedConfirmationIsRejected(): void
    {
        $client = $this->createClientWithoutReboot();
        UserFactory::createOne(['email' => self::EMAIL]);
        $this->requestReset($client, self::EMAIL);
        $client->request('GET', $this->lastResetLink());
        $client->followRedirect();

        $this->submitNewPassword($client, self::NEW_PASSWORD, 'Autre-Mot-De-Passe-2026');

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('body', 'Les mots de passe doivent être identiques.');
        self::assertTrue($this->passwordIsValid(self::OLD_PASSWORD));
        self::assertSame(1, $this->requestCount());
    }

    public function testInvalidCsrfTokenChangesNothing(): void
    {
        $client = $this->createClientWithoutReboot();
        UserFactory::createOne(['email' => self::EMAIL]);
        $this->requestReset($client, self::EMAIL);
        $client->request('GET', $this->lastResetLink());
        $crawler = $client->followRedirect();

        $form = $crawler->selectButton('Enregistrer le mot de passe')->form([
            'reset_password[plainPassword][first]' => self::NEW_PASSWORD,
            'reset_password[plainPassword][second]' => self::NEW_PASSWORD,
            'reset_password[_token]' => 'jeton-csrf-invalide',
        ]);
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertTrue($this->passwordIsValid(self::OLD_PASSWORD));
        self::assertSame(1, $this->requestCount());
    }

    public function testTamperedTokenIsRefused(): void
    {
        $client = $this->createClientWithoutReboot();
        UserFactory::createOne(['email' => self::EMAIL]);
        $this->requestReset($client, self::EMAIL);
        $link = $this->lastResetLink();
        $tampered = substr($link, 0, -1).(str_ends_with($link, 'A') ? 'B' : 'A');

        $client->request('GET', $tampered);
        $client->followRedirect();

        self::assertResponseRedirects('/forgot-password');
        self::assertTrue($this->passwordIsValid(self::OLD_PASSWORD));
    }

    public function testExpiredTokenIsRefused(): void
    {
        $client = $this->createClientWithoutReboot();
        UserFactory::createOne(['email' => self::EMAIL]);
        $this->requestReset($client, self::EMAIL);
        $link = $this->lastResetLink();

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement("UPDATE reset_password_request SET expires_at = '2000-01-01 00:00:00'");
        $em->clear();

        $client->request('GET', $link);
        $client->followRedirect();

        self::assertResponseRedirects('/forgot-password');
        self::assertTrue($this->passwordIsValid(self::OLD_PASSWORD));
    }

    private function createClientWithoutReboot(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        return $client;
    }

    private function requestReset(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/forgot-password');
        $form = $crawler->selectButton('Envoyer la demande')->form();
        $form['forgot_password[email]'] = $email;
        $client->submit($form);
    }

    private function submitNewPassword(KernelBrowser $client, string $first, string $second): void
    {
        $client->submitForm('Enregistrer le mot de passe', [
            'reset_password[plainPassword][first]' => $first,
            'reset_password[plainPassword][second]' => $second,
        ]);
    }

    private function login(KernelBrowser $client, string $password): void
    {
        $client->request('GET', '/login');
        $client->submitForm('Sign in', ['_username' => self::EMAIL, '_password' => $password]);
    }

    /** @return list<TemplatedEmail> */
    private function queuedEmails(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async');

        return array_map(static fn ($envelope) => $envelope->getMessage()->getMessage(), $transport->getSent());
    }

    private function lastResetLink(): string
    {
        $emails = $this->queuedEmails();

        return parse_url(end($emails)->getContext()['resetUrl'], PHP_URL_PATH);
    }

    private function passwordIsValid(string $plainPassword): bool
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);

        return $user instanceof User
            && static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $plainPassword);
    }

    private function requestCount(): int
    {
        return static::getContainer()->get(ResetPasswordRequestRepository::class)->count([]);
    }
}
