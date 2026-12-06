<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Vivace\AuditBundle\Entity\AuditEntry;

/**
 * @extends ServiceEntityRepository<AuditEntry>
 */
final class AuditEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditEntry::class);
    }

    /**
     * @return list<AuditEntry>
     */
    public function findByObject(string $object): array
    {
        // created_at has whole seconds, so the id orders the entries of the same second
        return $this->findBy(['object' => $object], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * @return list<AuditEntry>
     */
    public function findRecent(int $limit = 50): array
    {
        return $this->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], $limit);
    }
}
