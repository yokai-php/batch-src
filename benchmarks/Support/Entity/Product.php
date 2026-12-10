<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks\Support\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'product')]
class Product
{
    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue]
    public int $id;

    public function __construct(
        #[ORM\Column(unique: true)]
        public string $sku,
        #[ORM\Column]
        public string $name,
        #[ORM\Column]
        public string $email,
        #[ORM\Column]
        public string $description,
    ) {
    }
}
