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
 * Fixture of FlushIntegrityTest, audited: an element of Project::$labels that is itself audited.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_label')]
class Label implements AuditInterface, \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(#[ORM\Column(type: 'string')] private string $name)
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
