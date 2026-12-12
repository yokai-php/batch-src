<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Templating;

use Sonata\AdminBundle\Templating\TemplateRegistryInterface;

/**
 * Apply a prefix to every template names,
 * and add all variables required by a SonataAdminBundle template to the context.
 */
final readonly class SonataAdminTemplating implements TemplatingInterface
{
    public function __construct(
        private TemplateRegistryInterface $templates,
        private string $prefix,
    ) {
    }

    public function name(string $name): string
    {
        return \rtrim($this->prefix, '/') . '/' . \ltrim($name, '/');
    }

    public function context(array $context): array
    {
        return \array_merge([
            'base_template' => $this->templates->getTemplate('layout'),
            'filter_template' => $this->templates->getTemplate('filter'),
        ], $context);
    }
}
