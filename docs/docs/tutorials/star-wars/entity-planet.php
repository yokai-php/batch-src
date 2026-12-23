<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\Table(name: 'planet')]
#[UniqueEntity('name')]
class Planet
{
    #[ORM\Column(type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    public int $id;

    #[ORM\Column(type: 'string', unique: true)]
    #[Assert\NotNull]
    public string|null $name;

    #[ORM\Column(type: 'integer', nullable: true)]
    public int|null $rotationPeriod;

    #[ORM\Column(type: 'integer', nullable: true)]
    public int|null $orbitalPeriod;

    #[ORM\Column(type: 'integer', nullable: true)]
    public int|null $population;

    /**
     * @var array<int, string>
     */
    #[ORM\Column(type: 'json')]
    #[Assert\NotNull]
    public array $terrain;
}
