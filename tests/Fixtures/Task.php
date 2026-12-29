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
use Vivace\AuditBundle\Model\AuditInterface;

/**
 * Fixture of FlushIntegrityTest, audited: a child of Project::$tasks, which removes its orphans.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_task')]
class Task implements AuditInterface, \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class, inversedBy: 'tasks')]
    private ?Project $project = null;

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

    public function getProject(): ?Project
    {
        return $this->project;
    }

    public function setProject(?Project $project): void
    {
        $this->project = $project;
    }

    public function __toString(): string
    {
        return $this->title;
    }
}
