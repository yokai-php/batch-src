<?php

declare(strict_types=1);

use Yokai\Batch\BatchStatus;
use Yokai\Batch\Job\Item\ElementConfiguratorTrait;
use Yokai\Batch\Job\Item\InitializableInterface;
use Yokai\Batch\Job\Item\ItemWriterInterface;
use Yokai\Batch\Job\Item\TerminableInterface;
use Yokai\Batch\Job\JobExecutionAwareInterface;
use Yokai\Batch\Job\JobExecutionAwareTrait;

/**
 * A class of your application, that your writer must extend.
 */
abstract class BaseService
{
    protected function audit(string $message): void
    {
        // ...
    }
}

final class AuditedWriter extends BaseService implements
    ItemWriterInterface,
    InitializableInterface,
    TerminableInterface,
    JobExecutionAwareInterface
{
    use ElementConfiguratorTrait;
    use JobExecutionAwareTrait;

    public function __construct(
        private ItemWriterInterface $writer,
    ) {
    }

    public function initialize(): void
    {
        $this->configureElementJobContext($this->writer, $this->getJobExecution());
        $this->initializeElement($this->writer);
    }

    public function write(iterable $items): void
    {
        $this->audit('Writing a batch of items.');
        $this->writer->write($items);
    }

    public function terminate(BatchStatus $status): void
    {
        $this->terminateElement($this->writer, $status);
    }
}
