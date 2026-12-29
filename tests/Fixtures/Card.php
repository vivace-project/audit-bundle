<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;

/**
 * Fixture of FlushIntegrityTest, not audited: a child of Board::$cards, which removes its orphans.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_card')]
class Card implements \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Board::class, inversedBy: 'cards')]
    private ?Board $board = null;

    public function __construct(#[ORM\Column(type: 'string')] private string $title)
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBoard(): ?Board
    {
        return $this->board;
    }

    public function setBoard(?Board $board): void
    {
        $this->board = $board;
    }

    public function __toString(): string
    {
        return $this->title;
    }
}
