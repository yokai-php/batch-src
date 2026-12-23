<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\BatchStatus;

final class BatchStatusTest extends TestCase
{
    #[DataProvider('statuses')]
    public function testStatus(BatchStatus $status, string $label, bool $unsuccessful): void
    {
        self::assertSame($label, $status->name);
        self::assertSame($unsuccessful, $status->isUnsuccessful());
    }

    public function testFinished(): void
    {
        self::assertSame(
            [BatchStatus::Stopped, BatchStatus::Completed, BatchStatus::Abandoned, BatchStatus::Failed],
            \array_values(\array_filter(BatchStatus::cases(), fn(BatchStatus $status) => $status->isFinished())),
        );
    }

    public function testPrecedence(): void
    {
        $statuses = BatchStatus::cases();
        \usort($statuses, fn(BatchStatus $left, BatchStatus $right) => $left->precedence() <=> $right->precedence());

        self::assertSame(
            [
                BatchStatus::Pending,
                BatchStatus::Running,
                BatchStatus::Completed,
                BatchStatus::Stopped,
                BatchStatus::Abandoned,
                BatchStatus::Failed,
            ],
            $statuses,
        );
    }

    public static function statuses(): \Generator
    {
        yield 'completed' => [BatchStatus::Completed, 'Completed', false];
        yield 'pending' => [BatchStatus::Pending, 'Pending', false];
        yield 'running' => [BatchStatus::Running, 'Running', false];
        yield 'stopped' => [BatchStatus::Stopped, 'Stopped', true];
        yield 'abandoned' => [BatchStatus::Abandoned, 'Abandoned', true];
        yield 'failed' => [BatchStatus::Failed, 'Failed', true];
    }
}
