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

// Single table inheritance, so a reference can name a class that differs from the mapped one (SpecialTag). Only a
// collection target: Doctrine loads a to-one relation to a class with subclasses at once instead of using a proxy.
#[ORM\Entity]
#[ORM\Table(name: 'test_tag')]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorColumn(name: 'kind', type: 'string')]
#[ORM\DiscriminatorMap(['tag' => Tag::class, 'special' => SpecialTag::class])]
class Tag implements \Stringable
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
