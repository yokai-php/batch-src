<?php

declare(strict_types=1);

use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Job\Item\Exception\SkipItemException;
use Yokai\Batch\Job\Item\ItemJob;
use Yokai\Batch\Job\Item\ItemProcessorInterface;
use Yokai\Batch\Job\Item\Reader\Filesystem\JsonLinesReader;
use Yokai\Batch\Job\Item\Writer\Filesystem\JsonLinesWriter;
use Yokai\Batch\Job\JobExecutionAccessor;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\Parameters\JobExecutionParameterAccessor;
use Yokai\Batch\Launcher\SimpleJobLauncher;
use Yokai\Batch\Registry\JobContainer;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;

require __DIR__ . '/vendor/autoload.php';

final class ProductProcessor implements ItemProcessorInterface
{
    public function process(mixed $item): mixed
    {
        // A discontinued product is not an error: it is simply not imported.
        if (($item['discontinued'] ?? false) === true) {
            throw SkipItemException::justSkip($item);
        }

        // A price that is not positive is suspicious: skip the product and leave a warning.
        if ((float)$item['price'] <= 0) {
            throw SkipItemException::withWarning($item, \sprintf('Product %s has an invalid price.', $item['sku']));
        }

        // An impossible date is an error: skip the product and keep the details of the exception.
        try {
            $releasedOn = new DateTimeImmutable($item['released_on'], new DateTimeZone('UTC'));
            if ($releasedOn->format('Y-m-d') !== $item['released_on']) {
                throw new UnexpectedValueException(\sprintf('"%s" is not a real date.', $item['released_on']));
            }
        } catch (Exception $exception) {
            throw SkipItemException::onError($item, $exception);
        }

        return [
            'sku' => $item['sku'],
            'name' => \trim($item['name']),
            'price_in_cents' => (int)\round((float)$item['price'] * 100),
            'released_on' => $releasedOn->format('Y-m-d'),
        ];
    }
}

$directory = \sys_get_temp_dir() . '/yokai-batch-first-job';
$clock = new SystemClock();
$loggerFactory = new InMemoryJobExecutionLoggerFactory($clock);

$executionStorage = new FilesystemJobExecutionStorage(
    new JsonJobExecutionSerializer($loggerFactory),
    $loggerFactory,
    $directory . '/executions',
);

$importProducts = new ItemJob(
    2,
    new JsonLinesReader(new JobExecutionParameterAccessor('input')),
    new ProductProcessor(),
    new JsonLinesWriter(new JobExecutionParameterAccessor('output')),
    new JobExecutionTicker($executionStorage, $clock),
);

$launcher = new SimpleJobLauncher(
    new JobExecutionAccessor(
        new JobExecutionFactory(
            new UniqidJobExecutionIdGenerator(),
            new NullJobExecutionParametersBuilder(),
            $loggerFactory,
            $clock,
        ),
        $executionStorage,
    ),
    new JobExecutor(
        new JobRegistry(new JobContainer(['import-products' => $importProducts])),
        $executionStorage,
        null,
        $clock,
    ),
);

$execution = $launcher->launch('import-products', [
    'input' => __DIR__ . '/products.jsonl',
    'output' => $directory . '/products-imported.jsonl',
]);

echo 'Execution ', $execution->getId(), ': ', $execution->getStatus()->name, PHP_EOL;

foreach ($execution->getSummary()->all() as $name => $value) {
    echo '  ', $name, ' = ', $value, PHP_EOL;
}

foreach ($execution->getWarnings() as $warning) {
    echo 'Warning: ', $warning, ' (item ', $warning->getItemIndex(), ')', PHP_EOL;
}

$stored = $executionStorage->retrieve('import-products', $execution->getId());

echo 'Stored execution: ', $stored->getStatus()->name, ', ', $stored->getSummary()->get('write'), ' items written', PHP_EOL;

echo \file_get_contents($directory . '/products-imported.jsonl');
