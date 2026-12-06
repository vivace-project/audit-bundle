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
 * Audited entity with a decimal, which SQLite returns without trailing zeros ("10.5" for "10.50").
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_invoice')]
class Invoice implements AuditInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $note = null;

    public function __construct(
        #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
        private string $amount,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setAmount(string $amount): void
    {
        $this->amount = $amount;
    }

    public function setNote(?string $note): void
    {
        $this->note = $note;
    }
}
