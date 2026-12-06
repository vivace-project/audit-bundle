<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Admin;

use Vivace\AdminBundle\Model\AuditReaderInterface;
use Vivace\AdminBundle\Model\Revision;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Service\AuditHistory;

/**
 * The history of the Vivace admin ("History" on a record): its revisions are the audit entries of the record.
 *
 * @implements AuditReaderInterface<object>
 *
 * @internal
 */
final class AuditReader implements AuditReaderInterface
{
    /** How the admin joins the values of a composite identifier (ModelManager::ID_SEPARATOR of the ORM admin). */
    private const ID_SEPARATOR = '~';

    public function __construct(private readonly AuditHistory $history)
    {
    }

    public function find(string $className, $id, $revisionId): ?object
    {
        $entry = $this->entryOf($className, $id, $revisionId);

        return null === $entry ? null : $this->history->objectAt($entry);
    }

    public function findRevisionHistory(string $className, int $limit = 20, int $offset = 0): array
    {
        return array_map($this->revision(...), $this->history->entriesOfClass($className, $limit, $offset));
    }

    public function findRevision(string $className, $revisionId): ?Revision
    {
        $entry = $this->history->entry((int) $revisionId);

        return null === $entry ? null : $this->revision($entry);
    }

    public function findRevisions(string $className, $id): array
    {
        return array_map($this->revision(...), $this->history->entries($className, $this->ids($id)));
    }

    public function diff(string $className, $id, $oldRevisionId, $newRevisionId): array
    {
        $old = $this->entryOf($className, $id, $oldRevisionId);
        $new = $this->entryOf($className, $id, $newRevisionId);

        return null === $old || null === $new ? [] : $this->history->diff($old, $new);
    }

    /**
     * The entry of a revision, if it belongs to the record.
     *
     * @param class-string $className
     */
    private function entryOf(string $className, int|string $id, int|string $revisionId): ?AuditEntry
    {
        $entry = $this->history->entry((int) $revisionId);

        return null !== $entry && \in_array($entry->getObject(), $this->history->objectNames($className, $this->ids($id)), true) ? $entry : null;
    }

    private function revision(AuditEntry $entry): Revision
    {
        return new Revision($entry->getId() ?? 0, $entry->getCreatedAt(), $this->history->author($entry));
    }

    /**
     * @return list<string>
     */
    private function ids(int|string $id): array
    {
        return explode(self::ID_SEPARATOR, (string) $id);
    }
}
