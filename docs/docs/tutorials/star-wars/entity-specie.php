<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\Table(name: 'specie')]
#[UniqueEntity('name')]
class Specie
{
    #[ORM\Column(type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    public int $id;

    #[ORM\Column(type: 'string', unique: true)]
    #[Assert\NotNull]
    public string|null $name;

    #[ORM\Column(type: 'string', nullable: true)]
    public string|null $classification;

    #[ORM\Column(type: 'string', nullable: true)]
    public string|null $language;

    #[ORM\ManyToOne(targetEntity: Planet::class)]
    public Planet|null $homeWorld;
}
