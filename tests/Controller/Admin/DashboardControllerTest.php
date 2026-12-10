<?php

namespace App\Tests\Controller\Admin;

use App\DTO\DashboardStatsDTO;
use App\Entity\User;
use App\Service\StatisticsService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserProviderInterface;

class DashboardControllerTest extends WebTestCase
{
    public function testAdminSeesTheReferenceStatistics(): void
    {
        $client = $this->createClientAs(['ROLE_ADMIN']);
        $this->mockStats(new DashboardStatsDTO(
            totalBooks: 4,
            reservedBooks: 2,
            unreservedBooks: 2,
            totalReservations: 4,
            totalUsers: 3,
            totalCategories: 4,
            reservationRate: 50.0,
            booksByCategory: [
                ['category' => 'Science-fiction', 'total' => 3],
                ['category' => 'Aventure', 'total' => 2],
                ['category' => 'Fantasy', 'total' => 1],
            ],
            topReservedBooks: [
                ['id' => 1, 'title' => 'Dune', 'total' => 3],
                ['id' => 2, 'title' => 'Fondation', 'total' => 1],
            ],
        ));

        $page = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSame(['4', '2', '2', '4', '3', '4', '50,00 %'], $page->filter('.card-body p')->each(fn ($p) => $p->text()));
        self::assertSame(
            ['Science-fiction 3', 'Aventure 2', 'Fantasy 1'],
            $page->filter('table')->eq(0)->filter('tbody tr')->each(fn ($tr) => $tr->text()),
        );
        self::assertSame(
            ['1 Dune 3', '2 Fondation 1'],
            $page->filter('table')->eq(1)->filter('tbody tr')->each(fn ($tr) => $tr->text()),
        );
    }

    public function testEmptyLibraryShowsZeroRateAndEmptyTables(): void
    {
        $client = $this->createClientAs(['ROLE_ADMIN']);
        $this->mockStats(new DashboardStatsDTO(0, 0, 0, 0, 1, 0, 0.0, [], []));

        $page = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSame('0,00 %', $page->filter('.card-body p')->last()->text());
        self::assertSelectorTextContains('table:first-of-type tbody', 'Aucune donnée disponible.');
        self::assertAnySelectorTextContains('tbody', 'Aucun livre réservé.');
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $client = self::createClient();
        $this->mockStats(null);

        $client->request('GET', '/admin');

        self::assertResponseRedirects('/login');
    }

    public function testUserWithoutAdminRoleIsForbidden(): void
    {
        $client = $this->createClientAs(['ROLE_USER']);
        $this->mockStats(null);

        $client->request('GET', '/admin');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /** null = the statistics must never be computed */
    private function mockStats(?DashboardStatsDTO $stats): void
    {
        $service = $this->createMock(StatisticsService::class);
        if (null === $stats) {
            $service->expects(self::never())->method('getDashboardStats');
        } else {
            $service->expects(self::once())->method('getDashboardStats')->willReturn($stats);
        }
        self::getContainer()->set(StatisticsService::class, $service);
    }

    private function createClientAs(array $roles): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = (new User())->setEmail('admin@example.test')->setPassword('unused')->setRoles($roles);

        $provider = $this->createStub(UserProviderInterface::class);
        $provider->method('supportsClass')->willReturn(true);
        $provider->method('refreshUser')->willReturn($user);
        self::getContainer()->set('security.user.provider.concrete.app_user_provider', $provider);

        return $client->loginUser($user);
    }
}
