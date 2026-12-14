<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Framework\Attribute;

use Yokai\Batch\Registry\JobRegistry;

/**
 * Register the class as a job, in the {@see JobRegistry}, through autoconfiguration.
 * Without a name, the job is named after its service id: the class name, when services are discovered from a directory.
 * The attribute is not inherited: it must be set on each job class.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsJob
{
    public function __construct(
        /**
         * The job name as it will be registered in the {@see JobRegistry}.
         */
        public string|null $name = null,
    ) {
    }
}
