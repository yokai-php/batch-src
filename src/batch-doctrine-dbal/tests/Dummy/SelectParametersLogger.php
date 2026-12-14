<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Bridge\Doctrine\DBAL\Dummy;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Collects the parameters of each SELECT prepared statement,
 * logged by the {@see \Doctrine\DBAL\Logging\Middleware}.
 */
final class SelectParametersLogger extends AbstractLogger
{
    /**
     * @var list<array<int|string, mixed>>
     */
    public array $parameters = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $sql = $context['sql'] ?? null;
        if (\is_string($sql) && \str_starts_with($sql, 'SELECT') && isset($context['params'])) {
            $this->parameters[] = $context['params'];
        }
    }
}
