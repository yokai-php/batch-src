<?php

declare(strict_types=1);

use App\Entity\Product;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Factory\JobExecutionFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionParametersBuilder\NullJobExecutionParametersBuilder;
use Yokai\Batch\Factory\UniqidJobExecutionIdGenerator;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\ScalarRepresentation;
use Yokai\Batch\Reporting\TieredReportingPolicy;

$importPolicy = new TieredReportingPolicy(
    // warnings 1 to 100 in full, 101 to 5,000 reduced, then only counted
    warnings: [100 => Detail::Full, 5000 => Detail::Reduced],
    // failures 1 to 20 in full, 21 to 200 reduced, then only counted
    failures: [20 => Detail::Full, 200 => Detail::Reduced],
    // traces of the items skipped on error: 1 to 10 in full, 11 to 100 reduced, then none
    traces: [10 => Detail::Full, 100 => Detail::Reduced],
    // a reduced trace keeps its first 5 lines
    reducedTraceLines: 5,
    // a skipped product is represented by its SKU
    describeItem: fn(mixed $item) => $item instanceof Product ? $item->getSku() : ScalarRepresentation::of($item),
);

$clock = new SystemClock();
$factory = new JobExecutionFactory(
    new UniqidJobExecutionIdGenerator(),
    new NullJobExecutionParametersBuilder(),
    new InMemoryJobExecutionLoggerFactory($clock),
    $clock,
    // the policy of the jobs that have none of their own
    TieredReportingPolicy::default(),
    // the policy of some jobs, by job name
    ['import_products' => $importPolicy],
);
