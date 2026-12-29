<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\Fixtures;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fixture of FlushIntegrityTest, not audited: the same kinds of collections as Project, a ManyToMany (members) and a
 * OneToMany with orphan removal (cards), whose rows a flush must write unchanged next to audited entities.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_board')]
class Board implements \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /** @var Collection<int, Person> */
    #[ORM\ManyToMany(targetEntity: Person::class)]
    #[ORM\JoinTable(name: 'test_board_member')]
    private Collection $members;

    /** @var Collection<int, Card> */
    #[ORM\OneToMany(mappedBy: 'board', targetEntity: Card::class, cascade: ['persist'], orphanRemoval: true)]
    private Collection $cards;

    public function __construct(#[ORM\Column(type: 'string')] private string $name)
    {
        $this->members = new ArrayCollection();
        $this->cards = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return Collection<int, Person> */
    public function getMembers(): Collection
    {
        return $this->members;
    }

    /** @param Collection<int, Person> $members */
    public function setMembers(Collection $members): void
    {
        $this->members = $members;
    }

    /** @return Collection<int, Card> */
    public function getCards(): Collection
    {
        return $this->cards;
    }

    /** @param Collection<int, Card> $cards */
    public function setCards(Collection $cards): void
    {
        $this->cards = $cards;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
