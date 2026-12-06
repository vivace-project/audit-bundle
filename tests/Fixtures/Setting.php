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
 * Audited entity whose identifier is a string named "code" and that has no getId().
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_setting')]
class Setting implements AuditInterface
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'string')]
        private string $code,
        #[ORM\Column(type: 'string')]
        private string $value,
    ) {
    }

    public function setValue(string $value): void
    {
        $this->value = $value;
    }
}
