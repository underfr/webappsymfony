<?php

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use App\Service\EmailService;
use App\Service\PasswordResetService;
use App\Service\UserService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\InvalidResetPasswordTokenException;
use SymfonyCasts\Bundle\ResetPassword\Exception\TooManyPasswordRequestsException;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

class PasswordResetServiceTest extends TestCase
{
    public function testUnknownEmailDoesNotGenerateTokenOrSendEmail(): void
    {
        // Arrange
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())
            ->method('findOneBy')
            ->with(['email' => 'unknown@example.test'])
            ->willReturn(null);

        $helper = $this->createMock(ResetPasswordHelperInterface::class);
        $helper->expects(self::never())->method('generateResetToken');

        $emails = $this->createMock(EmailService::class);
        $emails->expects(self::never())->method('sendResetPasswordEmail');

        $service = $this->createService(users: $users, helper: $helper, emails: $emails);

        // Act
        $service->requestReset('unknown@example.test');

        // Assert : PHPUnit vérifie les attentes once() et never().
    }

    public function testKnownEmailSendsAnAbsoluteResetUrl(): void
    {
        $user = new User()->setEmail('reader@example.test');

        $users = $this->createStub(UserRepository::class);
        $users->method('findOneBy')->willReturn($user);

        // ResetPasswordToken est final : on crée un vrai objet au lieu d'un mock
        $helper = $this->createMock(ResetPasswordHelperInterface::class);
        $helper->expects(self::once())
            ->method('generateResetToken')
            ->with($user)
            ->willReturn(new ResetPasswordToken('fake-token', new \DateTimeImmutable('+30 minutes')));

        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->expects(self::once())
            ->method('generate')
            ->with('app_reset_password_link', ['token' => 'fake-token'], UrlGeneratorInterface::ABSOLUTE_PATH)
            ->willReturn('/reset-password/link/fake-token');

        $emails = $this->createMock(EmailService::class);
        $emails->expects(self::once())
            ->method('sendResetPasswordEmail')
            ->with($user, 'https://library.example.test/reset-password/link/fake-token');

        $service = $this->createService(users: $users, helper: $helper, emails: $emails, router: $router);

        $service->requestReset('reader@example.test');
    }

    public function testThrottledRequestSendsNothing(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('findOneBy')->willReturn(new User()->setEmail('reader@example.test'));

        $helper = $this->createStub(ResetPasswordHelperInterface::class);
        $helper->method('generateResetToken')
            ->willThrowException(new TooManyPasswordRequestsException(new \DateTimeImmutable('+30 minutes')));

        $emails = $this->createMock(EmailService::class);
        $emails->expects(self::never())->method('sendResetPasswordEmail');

        $service = $this->createService(users: $users, helper: $helper, emails: $emails);

        $service->requestReset('reader@example.test');
    }

    public function testRefusedTokenChangesNothing(): void
    {
        $helper = $this->createStub(ResetPasswordHelperInterface::class);
        $helper->method('validateTokenAndFetchUser')
            ->willThrowException(new InvalidResetPasswordTokenException());

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::never())->method('changePassword');

        $requests = $this->createMock(ResetPasswordRequestRepository::class);
        $requests->expects(self::never())->method('removeRequests');

        $service = $this->createService(helper: $helper, userService: $userService, requests: $requests);

        $this->expectException(InvalidResetPasswordTokenException::class);

        $service->resetPassword('bad-token', 'New-Password-123');
    }

    public function testValidTokenChangesPasswordAndRemovesRequests(): void
    {
        $user = new User()->setEmail('reader@example.test');

        $helper = $this->createStub(ResetPasswordHelperInterface::class);
        $helper->method('validateTokenAndFetchUser')->willReturn($user);

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())->method('changePassword')->with($user, 'New-Password-123');

        $requests = $this->createMock(ResetPasswordRequestRepository::class);
        $requests->expects(self::once())->method('removeRequests')->with($user);

        $service = $this->createService(helper: $helper, userService: $userService, requests: $requests);

        $service->resetPassword('good-token', 'New-Password-123');
    }

    private function createService(
        ?UserRepository $users = null,
        ?ResetPasswordHelperInterface $helper = null,
        ?EmailService $emails = null,
        ?UrlGeneratorInterface $router = null,
        ?UserService $userService = null,
        ?ResetPasswordRequestRepository $requests = null,
    ): PasswordResetService {
        // wrapInTransaction exécute vraiment le callback, sinon on ne testerait rien
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $func) => $func($em));

        return new PasswordResetService(
            userRepository: $users ?? $this->createStub(UserRepository::class),
            resetPasswordHelper: $helper ?? $this->createStub(ResetPasswordHelperInterface::class),
            emailService: $emails ?? $this->createStub(EmailService::class),
            urlGenerator: $router ?? $this->createStub(UrlGeneratorInterface::class),
            resetOrigin: 'https://library.example.test',
            userService: $userService ?? $this->createStub(UserService::class),
            em: $em,
            resetPasswordRequestRepository: $requests ?? $this->createStub(ResetPasswordRequestRepository::class),
        );
    }
}
