<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Job\Item\AbstractElementDecorator;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\ItemReaderInterface;
use Yokai\Batch\Job\Item\Processor\NullProcessor;
use Yokai\Batch\Job\Item\Reader\StaticIterableReader;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Storage\NullJobExecutionStorage;
use Yokai\Batch\Test\Job\Item\Reader\TestDebugReader;
use Yokai\Batch\Test\Job\Item\Writer\InMemoryWriter;
use Yokai\Batch\Logger\NullJobExecutionLogger;

class LimitReader extends AbstractElementDecorator implements ItemReaderInterface
{
    public function __construct(
        private ItemReaderInterface $reader,
        private int $limit,
    ) {
    }

    public function read(): iterable
    {
        $count = 0;
        foreach ($this->reader->read() as $index => $item) {
            if ($count++ >= $this->limit) {
                return;
            }

            yield $index => $item;
        }
    }

    protected function getDecoratedElements(): iterable
    {
        return [$this->reader];
    }
}

class LimitReaderTest extends TestCase
{
    public function testDecoratedReaderIsUsedProperly(): void
    {
        $decorated = new TestDebugReader(new StaticIterableReader([1, 2, 3, 4, 5]));
        $decorated->assertWasNotConfigured();
        $decorated->assertWasNotUsed();

        $writer = new InMemoryWriter();
        $job = new ItemJob(
            10,
            new LimitReader($decorated, 3),
            new NullProcessor(),
            $writer,
            new JobExecutionTicker(new NullJobExecutionStorage(), new SystemClock()),
        );
        $job->execute(JobExecution::createRoot('123', 'testing', new NullJobExecutionLogger()));

        self::assertSame([1, 2, 3], $writer->getItems());

        // It received the job execution, the job parameters and the summary.
        $decorated->assertWasConfigured();
        // It was initialized, read and terminated.
        $decorated->assertWasUsed();
        // It was told that the job completed.
        $decorated->assertWasTerminatedWith(BatchStatus::Completed);
    }
}
