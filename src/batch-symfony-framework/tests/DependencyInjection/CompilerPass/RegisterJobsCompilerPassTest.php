<?php

declare(strict_types=1);

namespace DependencyInjection\CompilerPass;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Yokai\Batch\Bridge\Symfony\Framework\DependencyInjection\CompilerPass\RegisterJobsCompilerPass;
use Yokai\Batch\Bridge\Symfony\Framework\UserInterface\Form\JobFilterType;
use Yokai\Batch\Exception\UndefinedJobException;
use Yokai\Batch\Job\JobInterface;
use Yokai\Batch\Registry\JobRegistry;
use Yokai\Batch\Tests\Bridge\Symfony\Framework\Fixtures\DummyJob;

final class RegisterJobsCompilerPassTest extends TestCase
{
    public function testProcess(): void
    {
        $container = $this->createContainer();
        $container->register(JobFilterType::class);

        $container->register(DummyJob::class, DummyJob::class)
            ->addTag('yokai_batch.job');
        $container->register('job.named.with.service.id', DummyJob::class)
            ->addTag('yokai_batch.job');
        $container->register('job.named.with.tag.attribute', DummyJob::class)
            ->addTag('yokai_batch.job', ['job' => 'job.name.in.attribute']);
        $container->register('job.unnamed.and.named.tags', DummyJob::class)
            ->addTag('yokai_batch.job')
            ->addTag('yokai_batch.job', ['job' => 'job.name.wins.over.service.id'])
            ->addTag('yokai_batch.job', ['job' => 'job.name.wins.over.service.id']);
        $container->register('job.manual.and.attribute.tags', DummyJob::class)
            ->addTag('yokai_batch.job')
            ->addTag('yokai_batch.job', ['job' => 'job.attribute.name.loses', 'attribute' => true])
            ->addTag('yokai_batch.job', ['job' => 'job.manual.name.wins']);
        $container->register('job.attribute.tag', DummyJob::class)
            ->addTag('yokai_batch.job')
            ->addTag('yokai_batch.job', ['job' => 'job.attribute.name', 'attribute' => true]);
        $container->register('job.with.two.names', DummyJob::class)
            ->addTag('yokai_batch.job', ['job' => 'job.first.name'])
            ->addTag('yokai_batch.job', ['job' => 'job.second.name']);
        $container->setParameter('job.class', DummyJob::class);
        $container->register('job.with.parameter.class', '%job.class%')
            ->addTag('yokai_batch.job');
        $container->register('job.parent', DummyJob::class)
            ->setAbstract(true);
        $container->setDefinition('job.child', new ChildDefinition('job.parent'))
            ->addTag('yokai_batch.job');

        (new RegisterJobsCompilerPass())->process($container);

        self::assertSame(
            [
                DummyJob::class,
                'job.named.with.service.id',
                'job.name.in.attribute',
                'job.name.wins.over.service.id',
                'job.manual.name.wins',
                'job.attribute.name',
                'job.first.name',
                'job.second.name',
                'job.with.parameter.class',
                'job.child',
            ],
            $container->getDefinition(JobFilterType::class)->getArgument('$jobs'),
        );

        $container->compile();

        self::assertInstanceOf(DummyJob::class, $this->getJob($container, DummyJob::class));
        self::assertInstanceOf(DummyJob::class, $this->getJob($container, 'job.named.with.service.id'));
        self::assertInstanceOf(DummyJob::class, $this->getJob($container, 'job.name.in.attribute'));
        self::assertInstanceOf(DummyJob::class, $this->getJob($container, 'job.name.wins.over.service.id'));
        self::assertInstanceOf(DummyJob::class, $this->getJob($container, 'job.manual.name.wins'));
        self::assertInstanceOf(DummyJob::class, $this->getJob($container, 'job.attribute.name'));
        self::assertInstanceOf(DummyJob::class, $this->getJob($container, 'job.first.name'));
        self::assertInstanceOf(DummyJob::class, $this->getJob($container, 'job.second.name'));
        self::assertInstanceOf(DummyJob::class, $this->getJob($container, 'job.with.parameter.class'));
        self::assertInstanceOf(DummyJob::class, $this->getJob($container, 'job.child'));
        self::assertNull($this->getJob($container, 'job.named.with.tag.attribute'));
        self::assertNull($this->getJob($container, 'job.unnamed.and.named.tags'));
        self::assertNull($this->getJob($container, 'job.with.two.names'));
        self::assertNull($this->getJob($container, 'job.attribute.name.loses'));
        self::assertNull($this->getJob($container, 'job.manual.and.attribute.tags'));
        self::assertNull($this->getJob($container, 'job.attribute.tag'));
    }

    public function testDuplicatedName(): void
    {
        $container = $this->createContainer();
        $container->register('job.first', DummyJob::class)
            ->addTag('yokai_batch.job', ['job' => 'import']);
        $container->register('job.second', DummyJob::class)
            ->addTag('yokai_batch.job', ['job' => 'import']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'Job name "import" is used by both "job.first" and "job.second" services. Every job must have a unique name.',
        );

        (new RegisterJobsCompilerPass())->process($container);
    }

    public function testDuplicatedNameWithServiceId(): void
    {
        $container = $this->createContainer();
        $container->register('import', DummyJob::class)
            ->addTag('yokai_batch.job');
        $container->register('job.import', DummyJob::class)
            ->addTag('yokai_batch.job', ['job' => 'import']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'Job name "import" is used by both "import" and "job.import" services. Every job must have a unique name.',
        );

        (new RegisterJobsCompilerPass())->process($container);
    }

    public function testNotAJob(): void
    {
        $container = $this->createContainer();
        $container->register('not.a.job', \stdClass::class)
            ->addTag('yokai_batch.job');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'Service "not.a.job" is tagged "yokai_batch.job", but its class "stdClass" does not implement "'
            . JobInterface::class . '".',
        );

        (new RegisterJobsCompilerPass())->process($container);
    }

    public function testNotAJobInParentDefinition(): void
    {
        $container = $this->createContainer();
        $container->register('not.a.job.parent', \stdClass::class)
            ->setAbstract(true);
        $container->setDefinition('not.a.job', new ChildDefinition('not.a.job.parent'))
            ->addTag('yokai_batch.job');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'Service "not.a.job" is tagged "yokai_batch.job", but its class "stdClass" does not implement "'
            . JobInterface::class . '".',
        );

        (new RegisterJobsCompilerPass())->process($container);
    }

    public function testEmptyName(): void
    {
        $container = $this->createContainer();
        $container->register('job.without.name', DummyJob::class)
            ->addTag('yokai_batch.job', ['job' => '']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Service "job.without.name" is tagged "yokai_batch.job" with an empty job name.');

        (new RegisterJobsCompilerPass())->process($container);
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(JobRegistry::class)
            ->setPublic(true);

        return $container;
    }

    private function getJob(ContainerBuilder $container, string $name): JobInterface|null
    {
        /** @var JobRegistry $registry */
        $registry = $container->get(JobRegistry::class);

        try {
            return $registry->get($name);
        } catch (UndefinedJobException) {
            return null;
        }
    }
}
