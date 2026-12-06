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
 * Audited entity with a composite identifier.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_translation')]
class Translation implements AuditInterface
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'string')]
        private string $locale,
        #[ORM\Id]
        #[ORM\Column(type: 'string')]
        private string $field,
        #[ORM\Column(type: 'string')]
        private string $text,
    ) {
    }

    public function setText(string $text): void
    {
        $this->text = $text;
    }
}
