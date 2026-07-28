<?php

declare(strict_types=1);

namespace Shared\Deletion\Middleware;

interface DeletionMetricsCollectorInterface
{
    /**
     * @param array<string, bool|float|int|string|null> $labels
     */
    public function increment(string $name, int|float $value = 1, array $labels = []): void;

    /**
     * @param array<string, bool|float|int|string|null> $labels
     */
    public function observe(string $name, int|float $value, array $labels = []): void;
}
