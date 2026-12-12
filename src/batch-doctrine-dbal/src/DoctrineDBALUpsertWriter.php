<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Doctrine\DBAL;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ConnectionRegistry;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Item\ItemWriterInterface;
use Yokai\Batch\Job\JobExecutionAwareInterface;
use Yokai\Batch\Job\JobExecutionAwareTrait;
use Yokai\Batch\Warning;

/**
 * This {@see ItemWriterInterface} will insert/update items to one or multiple tables,
 * via a Doctrine {@see Connection}.
 * All items must instance of {@see DoctrineDBALUpsert}.
 * Each batch of items is written in a transaction: every item of the batch is written, or none,
 * unless the transaction is disabled or a transaction of the caller is already active.
 */
final class DoctrineDBALUpsertWriter implements
    ItemWriterInterface,
    JobExecutionAwareInterface
{
    use JobExecutionAwareTrait;

    private Connection $connection;

    /**
     * @param bool $transactional
     *   Whether each batch of items is written in a transaction.
     *   When a transaction is already active on the connection, or when the connection is not in auto-commit mode,
     *   items are written in the transaction of the caller, without savepoint.
     *   Disable it for databases or tables that do not support transactions.
     */
    public function __construct(
        ConnectionRegistry $doctrine,
        string|null $connection = null,
        private readonly bool $transactional = true,
    ) {
        $connection ??= $doctrine->getDefaultConnectionName();
        /** @var Connection $connection */
        $connection = $doctrine->getConnection($connection);
        $this->connection = $connection;
    }

    public function write(iterable $items): void
    {
        ConnectionTransaction::run(
            $this->connection,
            $this->transactional,
            function () use ($items): void {
                $this->upsert($items);
            },
        );
    }

    /**
     * @param iterable<mixed> $items
     */
    private function upsert(iterable $items): void
    {
        foreach ($items as $item) {
            if (!$item instanceof DoctrineDBALUpsert) {
                throw UnexpectedValueException::type(DoctrineDBALUpsert::class, $item);
            }

            // if identity provided, try to update
            if ($item->getIdentity() !== []) {
                $affected = $this->connection->update($item->getTable(), $item->getData(), $item->getIdentity());
                if ($affected > 0) {
                    if ($affected > 1) {
                        $this->jobExecution->addWarning(
                            new Warning(
                                'Update affected more than one line.',
                                [],
                                ['table' => $item->getTable(), 'identity' => $item->getIdentity(), 'count' => $affected],
                            ),
                        );
                    }

                    continue; // update succeed
                }
            }

            // either no identity provided or update failed
            $this->connection->insert($item->getTable(), $item->getData());
        }
    }
}
