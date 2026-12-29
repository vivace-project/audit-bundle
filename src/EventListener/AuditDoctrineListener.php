<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\HttpFoundation\RequestStack;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Model\AuditAction;
use Vivace\AuditBundle\Model\AuditInterface;
use Vivace\AuditBundle\Service\AuditService;
use Vivace\AuditBundle\Subject\AuditSubjectProviderInterface;

/**
 * Records every change of an audited entity: one entry per entity and flush, holding its whole state before and after
 * the change. Every entry is written in the flush of the change, inside its transaction.
 *
 * Updates and deletes are recorded in onFlush and join the unit of work of the flush. Creates are written in
 * postPersist, right after the insert of their entity, through DBAL: an entry cannot join the unit of work while it
 * inserts, and a second flush is no way out, since Doctrine dispatches postFlush before it forgets the work of the
 * flush, so a flush in postFlush would run the collection deletions of the first one again and remove the rows it had
 * just inserted. A reference to an entity that has no identifier yet when its entry is recorded is completed in
 * postFlush.
 *
 * Registered per event via the `doctrine.event_listener` tag (see VivaceAuditBundle). Not an EventSubscriber: the
 * `doctrine.event_subscriber` tag was removed in doctrine-bundle 2.13.
 *
 * @internal
 */
final class AuditDoctrineListener
{
    /** @var list<array{entry: AuditEntry, entity: object}> entries that refer to entities inserted with them */
    private array $pendingReferences = [];

    /**
     * @param bool $ignoreDecimalNotation whether a decimal that only changes its notation ("10.5" to "10.50") is no
     *                                    change (the option ignore_decimal_notation)
     */
    public function __construct(
        private readonly AuditService $service,
        private readonly AuditSubjectProviderInterface $subjectProvider,
        private readonly ?RequestStack $requestStack = null,
        private readonly bool $ignoreDecimalNotation = false,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $manager = $args->getObjectManager();
        $unitOfWork = $manager->getUnitOfWork();

        // What changed per entity: its change set (fields, to-one relations, replaced collections) and the
        // collections changed in place, which are not part of any change set.
        /** @var array<int, array{entity: object, changeSet: array<string, mixed>, collections: array<string, PersistentCollection<array-key, object>>, cleared: array<string, bool>}> $changes */
        $changes = [];

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($this->isAudited($entity)) {
                $changes[spl_object_id($entity)] = ['entity' => $entity, 'changeSet' => $unitOfWork->getEntityChangeSet($entity), 'collections' => [], 'cleared' => []];
            }
        }

        $seen = [];
        $deleted = [];

        foreach ($unitOfWork->getScheduledCollectionDeletions() as $collection) {
            $deleted[spl_object_id($collection)] = true;
        }

        foreach ([...$unitOfWork->getScheduledCollectionUpdates(), ...$unitOfWork->getScheduledCollectionDeletions()] as $collection) {
            // A cleared and repopulated collection is scheduled for deletion and for update.
            if (isset($seen[spl_object_id($collection)])) {
                continue;
            }
            $seen[spl_object_id($collection)] = true;

            $owner = $collection->getOwner();

            // A new or deleted owner is recorded in full by its create or delete entry.
            if (null === $owner || !$this->isAudited($owner) || $unitOfWork->isScheduledForInsert($owner) || $unitOfWork->isScheduledForDelete($owner)) {
                continue;
            }

            // The owner no longer holds a collection it replaced; its change set has that change.
            $field = $this->fieldOf($manager, $owner, $collection);
            if (null === $field) {
                continue;
            }

            // A collection its owner still holds and that is scheduled for deletion was cleared, which resets the
            // snapshot Doctrine keeps of it: its diffs miss the removed elements, and stateBefore() reads them from the
            // database, which still holds them. Any other collection with empty diffs is unchanged.
            $cleared = isset($deleted[spl_object_id($collection)]);
            if (!$cleared && [] === $collection->getInsertDiff() && [] === $collection->getDeleteDiff()) {
                continue;
            }

            $changes[spl_object_id($owner)] ??= ['entity' => $owner, 'changeSet' => $unitOfWork->getEntityChangeSet($owner), 'collections' => [], 'cleared' => []];
            $changes[spl_object_id($owner)]['collections'][$field] = $collection;
            $changes[spl_object_id($owner)]['cleared'][$field] = $cleared;
        }

        $deletions = array_values(array_filter($unitOfWork->getScheduledEntityDeletions(), $this->isAudited(...)));

        if ([] === $changes && [] === $deletions) {
            return;
        }

        $auditMetadata = $manager->getClassMetadata(AuditEntry::class);
        $subject = $this->subjectProvider->getSubject();
        $context = $this->currentContext();

        $this->service->prefetch([...array_column($changes, 'entity'), ...$deletions]);

        try {
            foreach ($changes as $change) {
                $entity = $change['entity'];
                $new = $this->service->snapshot($entity);
                [$old, $changed] = $this->stateBefore($manager, $entity, $new, $change['changeSet'], $change['collections'], $change['cleared']);

                if (!$changed) {
                    continue;
                }

                $entry = $this->service->record($subject, $this->describe($manager, $entity), AuditAction::Update, $context, $old, $new);
                $unitOfWork->computeChangeSet($auditMetadata, $entry);

                if ($this->service->hasUnsavedReferences($entity, $new)) {
                    $this->pendingReferences[] = ['entry' => $entry, 'entity' => $entity];
                }
            }

            foreach ($deletions as $entity) {
                $entry = $this->service->record($subject, $this->describe($manager, $entity), AuditAction::Delete, $context, $this->service->snapshot($entity));
                $unitOfWork->computeChangeSet($auditMetadata, $entry);
            }
        } finally {
            $this->service->forgetPrefetched();
        }
    }

    /**
     * Forgets what a failed flush left: its entries were rolled back with it.
     */
    public function preFlush(PreFlushEventArgs $args): void
    {
        $this->pendingReferences = [];
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $entity = $args->getObject();

        if (!$this->isAudited($entity)) {
            return;
        }

        // No prefetch(): a new entity holds its collections loaded; snapshot() reads any other on its own. Doctrine 3
        // dispatches postPersist when everything of the flush is inserted, Doctrine 2 after each class, so a reference
        // to an entity of a later class may lack its identifier here.
        $new = $this->service->snapshot($entity);
        $entry = $this->service->recordIsolated($this->subjectProvider->getSubject(), $this->describe($args->getObjectManager(), $entity), AuditAction::Create, $this->currentContext(), [], $new);

        if ($this->service->hasUnsavedReferences($entity, $new)) {
            $this->pendingReferences[] = ['entry' => $entry, 'entity' => $entity];
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pendingReferences = $this->pendingReferences;
        $this->pendingReferences = [];

        foreach ($pendingReferences as $pending) {
            $this->service->completeDataNew($pending['entry'], $this->service->snapshot($pending['entity']));
        }
    }

    public function onClear(OnClearEventArgs $args): void
    {
        $this->pendingReferences = [];
    }

    /**
     * Manual registration for tests and setups without the container; in an application the `doctrine.event_listener`
     * tags do this.
     */
    public function register(EntityManagerInterface $entityManager): void
    {
        $entityManager->getEventManager()->addEventListener(
            [Events::preFlush, Events::onFlush, Events::postPersist, Events::postFlush, Events::onClear],
            $this,
        );
    }

    /**
     * The state before the change, and whether anything that is not #[AuditIgnore] changed.
     *
     * @param array<string, mixed>                                   $new
     * @param array<string, mixed>                                   $changeSet
     * @param array<string, PersistentCollection<array-key, object>> $collections changed in place
     * @param array<string, bool>                                    $cleared     which of them were cleared
     *
     * @return array{array<string, mixed>, bool}
     */
    private function stateBefore(EntityManagerInterface $manager, object $entity, array $new, array $changeSet, array $collections, array $cleared): array
    {
        $metadata = $manager->getClassMetadata($entity::class);
        $replaced = $changeSet;

        // A collection replaced by one with the same elements is no change. With ignore_decimal_notation, neither is a
        // decimal that only changed its notation: Doctrine compares decimals as strings, and SQLite returns "10.5" for
        // a stored "10.50", so saving a form that leaves the value alone would be a change.
        foreach ($changeSet as $name => $value) {
            if ($metadata->isCollectionValuedAssociation($name) && $this->sameElements($this->service->oldFromChangeSet($entity, $new, [$name => $value])[$name] ?? [], $new[$name] ?? [])) {
                unset($changeSet[$name]);
            } elseif ($this->ignoreDecimalNotation && $metadata->hasField($name) && 'decimal' === $metadata->getTypeOfField($name) && \is_array($value) && $this->sameNumber($value[0] ?? null, $value[1] ?? null)) {
                unset($changeSet[$name]);
            }
        }

        $old = $this->service->oldFromChangeSet($entity, $new, $changeSet);
        $changed = [] !== $this->service->filterChangeSet($entity, $changeSet);

        foreach ($collections as $field => $collection) {
            if (\array_key_exists($field, $replaced)) {
                continue; // replaced: the change set has its previous elements
            }

            // the snapshot of a cleared collection is empty, the database holds its elements until the flush
            $previous = $collection->isInitialized() && !($cleared[$field] ?? false)
                ? $this->service->references($collection->getSnapshot(), $metadata->getAssociationTargetClass($field))
                : $this->service->storedCollection($entity, $field);

            if ($this->service->isMasked($entity, $field)) {
                $previous = AuditService::MASK;
            } elseif ($this->sameElements($previous, $new[$field] ?? [])) {
                continue;
            }

            $old[$field] = $previous;
            $changed = $changed || !$this->service->isIgnored($entity, $field);
        }

        return [$old, $changed];
    }

    /**
     * Whether two decimals are the same number, without converting them to floats, which would lose precision.
     */
    private function sameNumber(mixed $a, mixed $b): bool
    {
        if (!is_numeric($a) || !is_numeric($b)) {
            return false;
        }

        $normalize = static function (int|float|string $number): string {
            $number = ltrim((string) $number, '+');
            if (str_contains($number, '.')) {
                $number = rtrim(rtrim($number, '0'), '.');
            }

            return \in_array($number, ['', '-', '-0'], true) ? '0' : $number;
        };

        return $normalize($a) === $normalize($b);
    }

    private function sameElements(mixed $a, mixed $b): bool
    {
        if (!\is_array($a) || !\is_array($b)) {
            return $a === $b;
        }

        $ids = static function (array $references): array {
            $ids = array_map(static fn (mixed $reference): string => json_encode(\is_array($reference) ? ($reference['id'] ?? null) : $reference, \JSON_THROW_ON_ERROR), $references);
            sort($ids);

            return $ids;
        };

        // References without an identifier (inserted in this flush) are always a change.
        return !\in_array('null', $ids($b), true) && $ids($a) === $ids($b);
    }

    /**
     * The field of the owner that holds the collection. Found by identity rather than through getMapping(), which
     * returns an array in ORM 2 and an object in ORM 3.
     *
     * @param PersistentCollection<array-key, object> $collection
     */
    private function fieldOf(EntityManagerInterface $manager, object $owner, PersistentCollection $collection): ?string
    {
        $metadata = $manager->getClassMetadata($owner::class);

        foreach ($metadata->getAssociationNames() as $name) {
            if ($metadata->isCollectionValuedAssociation($name) && $metadata->getFieldValue($owner, $name) === $collection) {
                return $name;
            }
        }

        return null;
    }

    private function isAudited(object $entity): bool
    {
        return $entity instanceof AuditInterface;
    }

    /**
     * Context stashed on the current request (by AuditContextHeaderListener, or any other code); empty on the CLI.
     *
     * @return array<string, mixed>
     */
    private function currentContext(): array
    {
        $context = $this->requestStack?->getCurrentRequest()?->attributes->get(AuditContextHeaderListener::REQUEST_ATTRIBUTE);
        if (!\is_array($context)) {
            return [];
        }

        // any code may set the attribute, so keep only what is a valid context: values under string keys
        return array_filter($context, static fn (mixed $key): bool => \is_string($key), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * "<Class>: <id>" for the audited object. Uses the Doctrine identifier from the metadata rather than a getId()
     * convention, so entities with a UUID, a differently named getter or a composite key are handled too.
     */
    private function describe(ObjectManager $manager, object $entity): string
    {
        // The class from the metadata: a classic Doctrine proxy is a subclass in the namespace Proxies\__CG__.
        $metadata = $manager->getClassMetadata($entity::class);
        $ids = $metadata->getIdentifierValues($entity);

        return $metadata->getName().': '.implode(', ', array_map(fn (mixed $id): string => $this->identifierAsString($id), $ids));
    }

    private function identifierAsString(mixed $id): string
    {
        $formatted = $this->service->format($id);

        return \is_scalar($formatted) ? (string) $formatted : get_debug_type($formatted);
    }
}
