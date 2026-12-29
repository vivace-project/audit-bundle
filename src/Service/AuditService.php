<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Service;

use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\PersistentCollection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;
use Vivace\AuditBundle\Attribute\AuditIgnore;
use Vivace\AuditBundle\Attribute\AuditMask;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Entity\AuditEntryFile;
use Vivace\AuditBundle\Model\AuditAction;
use Vivace\AuditBundle\Model\AuditCommandSubject;
use Vivace\AuditBundle\Model\AuditRequestSubject;
use Vivace\AuditBundle\Model\AuditSubjectInterface;

/**
 * Records audit entries and turns entities into the state an entry stores.
 *
 * The state of an entity holds every field, formatted for JSON, and every relation as a reference (see AuditEntry).
 * Reading it loads nothing: a related entity that is not loaded keeps its identifier without a label, and the stored
 * elements of collections that are not loaded come from one query per class and collection field (prefetch()).
 */
final class AuditService
{
    /**
     * Placeholder stored in place of a masked field's value. The real value is never read, so this only affects what
     * lands in the audit log; change detection runs on the actual entity values and is unaffected.
     */
    public const MASK = '***';

    /** Owners per query when the stored elements of collections are loaded. */
    private const PREFETCH_CHUNK = 500;

    /**
     * Per-class field policy derived from #[AuditIgnore] / #[AuditMask] attributes, cached for the service lifetime.
     *
     * @var array<string, array{ignored: list<string>, masked: list<string>}>
     */
    private array $fieldPolicyCache = [];

    /**
     * References to the stored elements of collections that are not loaded: class => field => owner => references.
     *
     * @var array<string, array<string, array<string, list<array<string, mixed>>>>>
     */
    private array $storedCollections = [];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Records an entry through the unit of work; it is written with the next flush.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $dataOld
     * @param array<string, mixed> $dataNew
     */
    public function record(AuditSubjectInterface $subject, ?string $object, AuditAction|string $action, array $context = [], array $dataOld = [], array $dataNew = [], ?\DateTimeImmutable $originatedAt = null): AuditEntry
    {
        $entry = new AuditEntry($subject->toArray(), $object, $action, $context, $dataOld, $dataNew, $originatedAt);

        $this->em->persist($entry);

        return $entry;
    }

    /**
     * Records an entry and flushes the entity manager.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $dataOld
     * @param array<string, mixed> $dataNew
     */
    public function recordAndFlush(AuditSubjectInterface $subject, ?string $object, AuditAction|string $action, array $context = [], array $dataOld = [], array $dataNew = [], ?\DateTimeImmutable $originatedAt = null): AuditEntry
    {
        $entry = $this->record($subject, $object, $action, $context, $dataOld, $dataNew, $originatedAt);

        $this->em->flush();

        return $entry;
    }

    /**
     * Records an entry through the DBAL-isolated write path: the entry is inserted immediately and does not take part
     * in the unit of work, so it needs no flush() and survives independently of a later one. Use it for events
     * recorded by hand; the Doctrine listener writes the entries of creates this way, inside the flush that inserts
     * their entities.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $dataOld
     * @param array<string, mixed> $dataNew
     */
    public function recordIsolated(AuditSubjectInterface $subject, ?string $object, AuditAction|string $action, array $context = [], array $dataOld = [], array $dataNew = [], ?\DateTimeImmutable $originatedAt = null): AuditEntry
    {
        $entry = new AuditEntry($subject->toArray(), $object, $action, $context, $dataOld, $dataNew, $originatedAt);

        $this->writeIsolated($entry);

        return $entry;
    }

    /**
     * Attaches a file to an entry that is not flushed yet; it is written together with the entry.
     */
    public function addFile(AuditEntry $entry, File $file): AuditEntry
    {
        $entryFile = new AuditEntryFile($entry, $file->getPathname(), $file->getMimeType(), $file->getContent());

        $this->em->persist($entryFile);
        $entry->addFile($entryFile);

        return $entry;
    }

    /**
     * The state of an entity as an entry stores it: every field formatted for JSON and every relation as a reference.
     * #[AuditMask] fields hold self::MASK, their real value is never read; #[AuditIgnore] fields are kept, they only
     * affect change detection.
     *
     * @return array<string, mixed>
     */
    public function snapshot(object $entity): array
    {
        $metadata = $this->em->getClassMetadata($entity::class);
        $masked = $this->fieldPolicy($entity)['masked'];

        $data = [];

        foreach ($metadata->getFieldNames() as $name) {
            $data[$name] = \in_array($name, $masked, true) ? self::MASK : $this->format($metadata->getFieldValue($entity, $name));
        }

        foreach ($metadata->getAssociationNames() as $name) {
            if (\in_array($name, $masked, true)) {
                $data[$name] = self::MASK;

                continue;
            }

            $value = $metadata->getFieldValue($entity, $name);
            $target = $metadata->getAssociationTargetClass($name);

            if ($metadata->isCollectionValuedAssociation($name)) {
                $data[$name] = $value instanceof PersistentCollection && !$value->isInitialized()
                    // the stored elements, plus the ones added without loading the collection, which are stored as well
                    // once the flush has written them
                    ? $this->distinct([...$this->storedCollection($entity, $name), ...$this->references($value->unwrap(), $target)])
                    : (is_iterable($value) ? $this->references($value, $target) : []);
            } else {
                $data[$name] = \is_object($value) ? $this->reference($value, $target) : null;
            }
        }

        return $data;
    }

    /**
     * A reference to a related entity: its identifier (null while it is not inserted yet), its class if that differs
     * from the mapped one, and its text if it is loaded and has one. Reading it never loads the entity.
     *
     * @param class-string $mappedClass the target class of the relation
     *
     * @return array<string, mixed>
     */
    public function reference(object $entity, string $mappedClass): array
    {
        $metadata = $this->em->getClassMetadata($entity::class);
        $ids = array_map($this->format(...), $metadata->getIdentifierValues($entity));

        $reference = ['id' => match (\count($ids)) {
            0 => null,
            1 => reset($ids),
            default => $ids,
        }];

        if ($metadata->getName() !== $this->em->getClassMetadata($mappedClass)->getName()) {
            $reference['class'] = $metadata->getName();
        }

        if ($entity instanceof \Stringable && !$this->em->getUnitOfWork()->isUninitializedObject($entity)) {
            $reference['label'] = (string) $entity;
        }

        return $reference;
    }

    /**
     * @param iterable<mixed> $entities
     * @param class-string    $mappedClass the target class of the relation
     *
     * @return list<array<string, mixed>>
     */
    public function references(iterable $entities, string $mappedClass): array
    {
        $references = [];

        foreach ($entities as $entity) {
            if (\is_object($entity)) {
                $references[] = $this->reference($entity, $mappedClass);
            }
        }

        return $references;
    }

    /**
     * Loads the stored elements of the collections of $entities that are not loaded, with one query per class and
     * collection field for all of them, so that snapshot() needs no query per entity. The result is kept until
     * forgetPrefetched().
     *
     * @param iterable<object> $entities
     */
    public function prefetch(iterable $entities): void
    {
        $pending = [];

        foreach ($entities as $entity) {
            $metadata = $this->em->getClassMetadata($entity::class);

            foreach ($metadata->getAssociationNames() as $field) {
                if (!$metadata->isCollectionValuedAssociation($field)) {
                    continue;
                }

                $value = $metadata->getFieldValue($entity, $field);

                if ($value instanceof PersistentCollection && !$value->isInitialized()
                    && !isset($this->storedCollections[$metadata->getName()][$field][$this->ownerKey($metadata, $entity)])) {
                    $pending[$metadata->getName()][$field][] = $entity;
                }
            }
        }

        foreach ($pending as $class => $fields) {
            foreach ($fields as $field => $owners) {
                foreach (array_chunk($owners, self::PREFETCH_CHUNK) as $chunk) {
                    $this->loadStoredCollections($class, $field, $chunk);
                }
            }
        }
    }

    public function forgetPrefetched(): void
    {
        $this->storedCollections = [];
    }

    /**
     * References to the elements of a collection as they are stored in the database, without loading the collection.
     *
     * @return list<array<string, mixed>>
     */
    public function storedCollection(object $owner, string $field): array
    {
        $metadata = $this->em->getClassMetadata($owner::class);
        $key = $this->ownerKey($metadata, $owner);

        if (!isset($this->storedCollections[$metadata->getName()][$field][$key])) {
            $this->loadStoredCollections($metadata->getName(), $field, [$owner]);
        }

        return $this->storedCollections[$metadata->getName()][$field][$key] ?? [];
    }

    /**
     * Whether a state holds a reference to an entity that has no identifier yet, because it is inserted in the same
     * flush.
     *
     * @param array<string, mixed> $data
     */
    public function hasUnsavedReferences(object $entity, array $data): bool
    {
        $metadata = $this->em->getClassMetadata($entity::class);

        foreach ($metadata->getAssociationNames() as $name) {
            $value = $data[$name] ?? null;
            $references = $metadata->isCollectionValuedAssociation($name) ? (\is_array($value) ? $value : []) : [$value];

            foreach ($references as $reference) {
                if (\is_array($reference) && \array_key_exists('id', $reference) && null === $reference['id']) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Replaces the state after the change of a written entry, once the entities it refers to have their identifiers.
     *
     * @internal
     *
     * @param array<string, mixed> $dataNew
     */
    public function completeDataNew(AuditEntry $entry, array $dataNew): void
    {
        $id = $entry->getId();
        if (null === $id) {
            return;
        }

        $metadata = $this->em->getClassMetadata(AuditEntry::class);
        $column = $metadata->getColumnName('dataNew');

        $this->em->getConnection()->update(
            $metadata->getTableName(),
            [$column => $dataNew],
            [$metadata->getSingleIdentifierColumnName() => $id],
            [$column => 'json'],
        );

        // The entry is read-only for Doctrine, so its object is brought up to date by reflection.
        $metadata->setFieldValue($entry, 'dataNew', $dataNew);
    }

    public function isIgnored(object $entity, string $field): bool
    {
        return \in_array($field, $this->fieldPolicy($entity)['ignored'], true);
    }

    public function isMasked(object $entity, string $field): bool
    {
        return \in_array($field, $this->fieldPolicy($entity)['masked'], true);
    }

    /**
     * Drop the #[AuditIgnore] (housekeeping) fields from a Doctrine change set. If the result is empty, the change
     * consists only of ignored fields and must not produce an audit entry. Used purely for the trigger decision: the
     * ignored fields' values are still logged (via snapshot()) when some other field triggers an entry.
     *
     * @param array<string, mixed> $changeSet UnitOfWork::getEntityChangeSet() result
     *
     * @return array<string, mixed>
     */
    public function filterChangeSet(object $entity, array $changeSet): array
    {
        return array_diff_key($changeSet, array_flip($this->fieldPolicy($entity)['ignored']));
    }

    /**
     * Rebuild the state before a change from the state after it by reverting every field of a Doctrine change set to
     * its old value. Safe inside onFlush, because it does not recompute the change sets. Masked fields keep
     * self::MASK. Collections changed in place are not part of an entity change set; the listener reverts them.
     *
     * @param array<string, mixed> $new       the state after the change, see snapshot()
     * @param array<string, mixed> $changeSet [old, new] pairs for fields and to-one relations; for a replaced
     *                                        collection the previous collection (ORM 3) or an [old, new] pair (ORM 2)
     *
     * @return array<string, mixed>
     */
    public function oldFromChangeSet(object $entity, array $new, array $changeSet): array
    {
        $metadata = $this->em->getClassMetadata($entity::class);
        $old = $new;

        foreach ($changeSet as $name => $change) {
            if (!\array_key_exists($name, $old)) {
                continue;
            }

            if ($this->isMasked($entity, $name)) {
                $old[$name] = self::MASK;

                continue;
            }

            $previous = match (true) {
                $change instanceof Collection => $change,
                \is_array($change) => $change[0] ?? null,
                default => $change,
            };

            if (!$metadata->hasAssociation($name)) {
                $old[$name] = $this->format($previous);
            } elseif ($metadata->isCollectionValuedAssociation($name)) {
                // The owner already holds the new collection, so the database still has the previous elements.
                $old[$name] = $previous instanceof PersistentCollection && !$previous->isInitialized()
                    ? $this->storedCollection($entity, $name)
                    : (is_iterable($previous) ? $this->references($previous, $metadata->getAssociationTargetClass($name)) : []);
            } else {
                $old[$name] = \is_object($previous) ? $this->reference($previous, $metadata->getAssociationTargetClass($name)) : null;
            }
        }

        return $old;
    }

    /**
     * Normalise a single value into a JSON-storable representation. Never throws on objects without __toString and
     * never silently drops a value.
     */
    public function format(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::RFC3339_EXTENDED);
        }

        // an enum by its value, as Doctrine stores it, so that AuditHistory can restore it
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        // the format of DBAL's dateinterval type
        if ($value instanceof \DateInterval) {
            return $value->format('%RP%YY%MM%DDT%HH%IM%SS');
        }

        if ($value instanceof \JsonSerializable) {
            return $value->jsonSerialize();
        }

        if (is_iterable($value)) {
            $formatted = [];

            foreach ($value as $key => $item) {
                // keys of generic iterables can be anything; only integers and strings survive as JSON keys
                $formatted[\is_int($key) || \is_string($key) ? $key : \count($formatted)] = $this->format($item);
            }

            return $formatted;
        }

        if (\is_object($value)) {
            return $value instanceof \Stringable ? (string) $value : $value::class;
        }

        return $value;
    }

    public function buildSubjectFromRequest(Request $request, ?UserInterface $user): AuditRequestSubject
    {
        $subject = new AuditRequestSubject();

        $subject->browser = $request->headers->get('user-agent');
        $subject->ip = $request->getClientIp();

        if ($user instanceof UserInterface) {
            $subject->user = $user->getUserIdentifier();
        }

        return $subject;
    }

    public function buildSubjectFromCommand(Command $command): AuditCommandSubject
    {
        $subject = new AuditCommandSubject();
        $subject->command = $command->getName();

        return $subject;
    }

    /**
     * Insert an audit entry straight through DBAL instead of the unit of work. Column names and value serialisation
     * (JSON, datetime) are read from the entity metadata, so a custom naming strategy is respected. The row is written
     * immediately and shares the ORM connection, so an outer transaction still wraps it. The generated id is written
     * back onto $entry.
     */
    private function writeIsolated(AuditEntry $entry): void
    {
        $connection = $this->em->getConnection();
        $metadata = $this->em->getClassMetadata(AuditEntry::class);

        $data = [];
        $types = [];

        foreach ($metadata->getFieldNames() as $field) {
            if ($metadata->isIdentifier($field)) {
                continue; // generated by the database
            }

            $column = $metadata->getColumnName($field);
            $data[$column] = $metadata->getFieldValue($entry, $field);
            // the DBAL type name lets DBAL convert the value (JSON, dates)
            $type = $metadata->getTypeOfField($field);
            if (null !== $type) {
                $types[$column] = $type;
            }
        }

        $connection->insert($metadata->getTableName(), $data, $types);

        $metadata->setFieldValue($entry, $metadata->getSingleIdentifierFieldName(), (int) $connection->lastInsertId());
    }

    /**
     * The references without the repetitions of an element: a collection holds an element once. References without an
     * identifier are kept, they are elements that are not inserted yet.
     *
     * @param list<array<string, mixed>> $references
     *
     * @return list<array<string, mixed>>
     */
    private function distinct(array $references): array
    {
        $distinct = [];
        $seen = [];

        foreach ($references as $reference) {
            if (null !== ($reference['id'] ?? null)) {
                $key = json_encode([$reference['id'], $reference['class'] ?? null], \JSON_THROW_ON_ERROR);

                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }

            $distinct[] = $reference;
        }

        return $distinct;
    }

    /**
     * Loads the stored elements of a collection field for a set of owners into $storedCollections.
     *
     * @param class-string $class
     * @param list<object> $owners
     */
    private function loadStoredCollections(string $class, string $field, array $owners): void
    {
        $ownerMetadata = $this->em->getClassMetadata($class);
        $targetMetadata = $this->em->getClassMetadata($ownerMetadata->getAssociationTargetClass($field));

        foreach ($owners as $owner) {
            $this->storedCollections[$class][$field][$this->ownerKey($ownerMetadata, $owner)] = [];
        }

        $simple = !$ownerMetadata->isIdentifierComposite && !$targetMetadata->isIdentifierComposite
            && !$ownerMetadata->containsForeignIdentifier && !$targetMetadata->containsForeignIdentifier;

        if ($simple) {
            $ownerId = $ownerMetadata->getSingleIdentifierFieldName();
            $targetId = $targetMetadata->getSingleIdentifierFieldName();

            $rows = $this->em->createQueryBuilder()
                ->select('o.'.$ownerId.' AS owner_id', 't.'.$targetId.' AS target_id')
                ->from($class, 'o')
                ->join('o.'.$field, 't')
                ->where('o IN (:owners)')
                ->setParameter('owners', $owners)
                ->orderBy('t.'.$targetId)
                ->getQuery()
                ->getScalarResult();

            foreach ($rows as $row) {
                if (!\is_array($row)) {
                    continue;
                }
                $key = $this->keyOf([$this->phpValue($ownerMetadata, $ownerId, $row['owner_id'] ?? null)]);
                $this->storedCollections[$class][$field][$key][] = $this->storedReference($targetMetadata, [$this->phpValue($targetMetadata, $targetId, $row['target_id'] ?? null)]);
            }

            return;
        }

        // Composite or derived identifiers: one query per owner, with every identifier field of the target.
        $targetIds = $targetMetadata->getIdentifierFieldNames();

        foreach ($owners as $owner) {
            $select = array_map(static fn (string $id, int $i): string => 't.'.$id.' AS id_'.$i, $targetIds, array_keys($targetIds));
            $rows = $this->em->createQueryBuilder()
                ->select($select)
                ->from($class, 'o')
                ->join('o.'.$field, 't')
                ->where('o = :owner')
                ->setParameter('owner', $owner)
                ->getQuery()
                ->getScalarResult();

            $key = $this->ownerKey($ownerMetadata, $owner);
            foreach ($rows as $row) {
                if (!\is_array($row)) {
                    continue;
                }
                $ids = [];
                foreach ($targetIds as $i => $id) {
                    $ids[$id] = $this->phpValue($targetMetadata, $id, $row['id_'.$i] ?? null);
                }
                $this->storedCollections[$class][$field][$key][] = $this->storedReference($targetMetadata, $ids);
            }
        }
    }

    /**
     * A reference to a stored element of a collection: like any other when the element is loaded anyway (its class and
     * text), else its identifier alone. Looking it up in the identity map loads nothing.
     *
     * @param ClassMetadata<object> $metadata the target class of the collection
     * @param array<mixed>          $ids      the identifier values of the element, in the order of its identifier
     *
     * @return array<string, mixed>
     */
    private function storedReference(ClassMetadata $metadata, array $ids): array
    {
        $entity = $this->em->getUnitOfWork()->tryGetById(1 === \count($ids) ? reset($ids) : $ids, $metadata->rootEntityName);

        if (\is_object($entity)) {
            return $this->reference($entity, $metadata->getName());
        }

        $formatted = array_map($this->format(...), $ids);

        return ['id' => 1 === \count($formatted) ? reset($formatted) : $formatted];
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function phpValue(ClassMetadata $metadata, string $field, mixed $value): mixed
    {
        $type = $metadata->getTypeOfField($field);

        return null === $type || null === $value ? $value : Type::getType($type)->convertToPHPValue($value, $this->em->getConnection()->getDatabasePlatform());
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function ownerKey(ClassMetadata $metadata, object $owner): string
    {
        return $this->keyOf(array_values($metadata->getIdentifierValues($owner)));
    }

    /**
     * @param list<mixed> $ids
     */
    private function keyOf(array $ids): string
    {
        return json_encode(array_map($this->format(...), $ids), \JSON_THROW_ON_ERROR);
    }

    /**
     * Resolve (and cache) the ignored/masked property names for an entity from its #[AuditIgnore] / #[AuditMask]
     * attributes. Uses the Doctrine metadata name so proxies resolve to the real entity class.
     *
     * @return array{ignored: list<string>, masked: list<string>}
     */
    private function fieldPolicy(object $entity): array
    {
        $class = $this->em->getClassMetadata($entity::class)->getName();

        if (isset($this->fieldPolicyCache[$class])) {
            return $this->fieldPolicyCache[$class];
        }

        $ignored = [];
        $masked = [];

        foreach ((new \ReflectionClass($class))->getProperties() as $property) {
            if ([] !== $property->getAttributes(AuditIgnore::class)) {
                $ignored[] = $property->getName();
            }

            if ([] !== $property->getAttributes(AuditMask::class)) {
                $masked[] = $property->getName();
            }
        }

        return $this->fieldPolicyCache[$class] = ['ignored' => $ignored, 'masked' => $masked];
    }
}
