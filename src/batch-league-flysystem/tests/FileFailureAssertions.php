<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\League\Flysystem;

use Yokai\Batch\JobExecution;

trait FileFailureAssertions
{
    /**
     * @param class-string          $class
     * @param array<string, string> $parameters
     */
    private static function assertSingleFileFailure(
        JobExecution $execution,
        string $class,
        string $message,
        array $parameters,
    ): void {
        $failures = $execution->getFailures();
        self::assertCount(1, $failures);
        self::assertSame($class, $failures[0]->getClass());
        self::assertSame($message, (string)$failures[0]);
        self::assertSame($parameters, $failures[0]->getParameters());

        // The failure is logged in a single line, that names the files
        $logs = $execution->getLogger()->getLogsContent();
        self::assertSame(1, \substr_count($logs, 'ERROR:'), $logs);
        self::assertStringContainsString('ERROR: ' . $message . ' []', $logs);
    }
}
