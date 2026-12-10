<?php

namespace App\DTO;

final readonly class DashboardStatsDTO
{
    /**
     * @param list<array{category: string, total: int}>      $booksByCategory
     * @param list<array{id: int, title: string, total: int}> $topReservedBooks
     */
    public function __construct(
        public int $totalBooks,
        public int $reservedBooks,
        public int $unreservedBooks,
        public int $totalReservations,
        public int $totalUsers,
        public int $totalCategories,
        public float $reservationRate,
        public array $booksByCategory,
        public array $topReservedBooks,
    ) {}
}
