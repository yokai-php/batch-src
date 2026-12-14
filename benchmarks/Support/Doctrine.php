<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\AbstractManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\Proxy;
use InvalidArgumentException;
use Yokai\Batch\Sources\Benchmarks\Support\Entity\Product;

/**
 * A Doctrine registry over one SQLite database file, with an entity manager knowing the Product entity.
 * A database file, not an in-memory database, so that each benchmark iteration reads data seeded once,
 * and so that commits cost what they cost on a real database.
 */
final class Doctrine extends AbstractManagerRegistry
{
    private EntityManager|null $manager = null;

    private function __construct(
        private readonly Connection $connection,
    ) {
        parent::__construct('ORM', ['default' => 'connection'], ['default' => 'manager'], 'default', 'default', Proxy::class);
    }

    public static function open(string $file): self
    {
        return new self(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]));
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function manager(): EntityManager
    {
        if ($this->manager === null) {
            $config = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/Entity'], false);
            if (\PHP_VERSION_ID >= 80400) {
                $config->enableNativeLazyObjects(true);
            } else {
                $config->setProxyDir(\sys_get_temp_dir());
                $config->setProxyNamespace('YokaiBatchBenchmarksProxies');
                $config->setAutoGenerateProxyClasses(true);
            }
            $this->manager = new EntityManager($this->connection, $config);
        }

        return $this->manager;
    }

    /**
     * Creates the product table and inserts $count products, with the SKUs of {@see ProductRows}.
     */
    public function seedProducts(int $count): void
    {
        $manager = $this->manager();
        $schema = new SchemaTool($manager);
        $schema->dropSchema([$manager->getClassMetadata(Product::class)]);
        $schema->createSchema([$manager->getClassMetadata(Product::class)]);

        $this->connection->transactional(function (Connection $connection) use ($count): void {
            $description = \str_repeat('lorem ipsum ', 20);
            for ($index = 1; $index <= $count; $index++) {
                $connection->insert('product', [
                    'sku' => ProductRows::sku($index),
                    'name' => 'Product ' . $index,
                    'email' => 'contact' . $index . '@example.com',
                    'description' => $description,
                ]);
            }
        });
    }

    public function getManagerForClass(string $class): ObjectManager|null
    {
        return $class === Product::class ? $this->manager() : null;
    }

    protected function getService(string $name): object
    {
        return match ($name) {
            'connection' => $this->connection,
            'manager' => $this->manager(),
            default => throw new InvalidArgumentException(\sprintf('Unknown service "%s".', $name)),
        };
    }

    protected function resetService(string $name): void
    {
    }
}
