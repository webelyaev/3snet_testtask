<?php

declare(strict_types=1);

namespace Shared\Deletion\Middleware;

use Throwable;

final class MetricsDeletionMiddleware implements DeletionMiddlewareInterface
{
    private const OPERATION = 'operation';
    private const ROOT = 'root';
    private const CHILDREN = 'children';
    private const DETACH = 'detach';

    /** @var array<string, int> */
    private array $startedAt = [];

    /** @var array<int, string> */
    private array $dryRunByRoot = [];

    /**
     * @param list<string> $supportedEntityClasses
     */
    public function __construct(
        private readonly DeletionMetricsCollectorInterface $metrics,
        private readonly array $supportedEntityClasses = []
    )
    {
    }

    public function supports(string $entityClass): bool
    {
        return $this->supportedEntityClasses === []
            || in_array($entityClass, $this->supportedEntityClasses, true);
    }

    public function beforeOperation(object $root, bool $dryRun): void
    {
        $this->dryRunByRoot[spl_object_id($root)] = $dryRun ? 'true' : 'false';

        $labels = $this->rootLabels($root);
        $this->metrics->increment('deletion.operation.started', 1, $labels);
        $this->start($root, self::OPERATION);
    }

    public function afterOperation(object $root, bool $dryRun): void
    {
        try {
            $labels = $this->rootLabels($root);
            $this->metrics->increment('deletion.operation.completed', 1, $labels);
            $this->observeDuration('deletion.operation.duration_seconds', $root, self::OPERATION, $labels);
        } finally {
            $this->clearRootState($root);
        }
    }

    public function onOperationFailure(object $root, bool $dryRun, Throwable $exception): void
    {
        try {
            $labels = $this->rootLabels($root) + ['exception' => $exception::class];
            $this->metrics->increment('deletion.operation.failed', 1, $labels);
            $this->observeDuration('deletion.operation.duration_seconds', $root, self::OPERATION, $labels);
        } finally {
            $this->clearRootState($root);
        }
    }

    public function beforeDetachRelations(string $parentClass, string $childClass, array $childIds, array $relation, object $root): void
    {
        $labels = $this->relationLabels($root, $parentClass, $childClass);

        $this->metrics->increment('deletion.relations.detach.started', 1, $labels);
        $this->metrics->increment('deletion.relations.detach.items', count($childIds), $labels);
        $this->start($root, self::DETACH, $parentClass, $childClass);
    }

    public function afterDetachRelations(string $parentClass, string $childClass, array $childIds, array $relation, object $root): void
    {
        $labels = $this->relationLabels($root, $parentClass, $childClass);

        $this->metrics->increment('deletion.relations.detach.completed', 1, $labels);
        $this->observeDuration('deletion.relations.detach.duration_seconds', $root, self::DETACH, $labels, $parentClass, $childClass);
    }

    public function beforeDeleteChildren(string $childClass, array $childIds, object $root): void
    {
        $labels = $this->childLabels($root, $childClass);

        $this->metrics->increment('deletion.children.started', 1, $labels);
        $this->metrics->increment('deletion.children.items', count($childIds), $labels);
        $this->start($root, self::CHILDREN, $childClass);
    }

    public function afterDeleteChildren(string $childClass, array $childIds, object $root): void
    {
        $labels = $this->childLabels($root, $childClass);

        $this->metrics->increment('deletion.children.completed', 1, $labels);
        $this->observeDuration('deletion.children.duration_seconds', $root, self::CHILDREN, $labels, $childClass);
    }

    public function beforeDeleteRoot(object $root): void
    {
        $labels = $this->rootLabels($root);

        $this->metrics->increment('deletion.root.started', 1, $labels);
        $this->start($root, self::ROOT);
    }

    public function afterDeleteRoot(object $root): void
    {
        $labels = $this->rootLabels($root);

        $this->metrics->increment('deletion.root.completed', 1, $labels);
        $this->observeDuration('deletion.root.duration_seconds', $root, self::ROOT, $labels);
    }

    /**
     * @return array<string, string>
     */
    private function rootLabels(object $root): array
    {
        return [
            'root_class' => $root::class,
            'dry_run' => $this->dryRunByRoot[spl_object_id($root)] ?? 'unknown',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function childLabels(object $root, string $childClass): array
    {
        return $this->rootLabels($root) + [
            'child_class' => $childClass,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function relationLabels(object $root, string $parentClass, string $childClass): array
    {
        return $this->rootLabels($root) + [
            'parent_class' => $parentClass,
            'child_class' => $childClass,
        ];
    }

    private function start(object $root, string $operation, string ...$parts): void
    {
        $this->startedAt[$this->timerKey($root, $operation, ...$parts)] = hrtime(true);
    }

    /**
     * @param array<string, bool|float|int|string|null> $labels
     */
    private function observeDuration(string $metricName, object $root, string $operation, array $labels, string ...$parts): void
    {
        $key = $this->timerKey($root, $operation, ...$parts);

        if (!isset($this->startedAt[$key])) {
            return;
        }

        $duration = (hrtime(true) - $this->startedAt[$key]) / 1_000_000_000;
        unset($this->startedAt[$key]);

        $this->metrics->observe($metricName, $duration, $labels);
    }

    private function timerKey(object $root, string $operation, string ...$parts): string
    {
        return implode("\0", [spl_object_id($root), $operation, ...$parts]);
    }

    private function clearRootState(object $root): void
    {
        $rootId = spl_object_id($root);
        unset($this->dryRunByRoot[$rootId]);

        $prefix = $rootId . "\0";
        foreach (array_keys($this->startedAt) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->startedAt[$key]);
            }
        }
    }
}
