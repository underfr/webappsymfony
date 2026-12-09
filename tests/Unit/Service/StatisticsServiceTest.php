<?php

namespace App\Tests\Unit\Service;

use App\Repository\BookRepository;
use App\Repository\CategoryRepository;
use App\Repository\UserRepository;
use App\Service\StatisticsService;
use PHPUnit\Framework\TestCase;

class StatisticsServiceTest extends TestCase
{
    public function testComputesRateAndNormalizesRows(): void
    {
        $books = $this->createStub(BookRepository::class);
        $books->method('countBooks')->willReturn(4);
        $books->method('countReservedBooks')->willReturn(2);
        // Some drivers return the counters as strings
        $books->method('countBooksByCategory')->willReturn([['category' => 'Science-fiction', 'total' => '3']]);
        $books->method('findTopReservedBooks')->willReturn([['id' => '1', 'title' => 'Dune', 'total' => '3']]);

        $stats = $this->createService($books)->getDashboardStats();

        self::assertSame(50.0, $stats->reservationRate);
        self::assertSame([['category' => 'Science-fiction', 'total' => 3]], $stats->booksByCategory);
        self::assertSame([['id' => 1, 'title' => 'Dune', 'total' => 3]], $stats->topReservedBooks);
    }

    public function testRateIsZeroWithoutBooks(): void
    {
        $books = $this->createStub(BookRepository::class);
        $books->method('countBooks')->willReturn(0);

        $stats = $this->createService($books)->getDashboardStats();

        self::assertSame(0.0, $stats->reservationRate);
        self::assertSame([], $stats->booksByCategory);
        self::assertSame([], $stats->topReservedBooks);
    }

    private function createService(BookRepository $books): StatisticsService
    {
        return new StatisticsService(
            $books,
            $this->createStub(CategoryRepository::class),
            $this->createStub(UserRepository::class),
        );
    }
}
