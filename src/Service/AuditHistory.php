<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Service;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Model\AuditAction;

/**
 * The history of audited entities, read from their entries: the entries of an object, its state at a revision (an
 * entry), the object itself as it was then, and the values of an entry in a readable form.
 *
 * The state at a revision is the state after all entries of the object up to it, so entries written before every
 * entry held the whole state, and those that only held a changed collection, give the whole state as well. A relation
 * of such an older entry is only a text: an object restored from it has no relations there.
 */
final class AuditHistory
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * The names under which entries record an entity: "<class>: <identifier>", for the class and its subclasses.
     *
     * @param class-string $class
     * @param list<string> $ids   the identifier values, in the order of the identifier fields
     *
     * @return list<string>
     */
    public function objectNames(string $class, array $ids): array
    {
        $metadata = $this->em->getClassMetadata($class);
        $identifier = implode(', ', $ids);

        return array_map(static fn (string $name): string => $name.': '.$identifier, [$metadata->getName(), ...$metadata->subClasses]);
    }

    /**
     * The entries of one entity, newest first.
     *
     * @param class-string $class
     * @param list<string> $ids
     *
     * @return list<AuditEntry>
     */
    public function entries(string $class, array $ids): array
    {
        return $this->query($this->em->createQueryBuilder()
            ->select('e')
            ->from(AuditEntry::class, 'e')
            ->where('e.object IN (:objects)')
            ->setParameter('objects', $this->objectNames($class, $ids))
            ->orderBy('e.id', 'DESC'));
    }

    /**
     * The entries of all entities of a class, newest first.
     *
     * @param class-string $class
     *
     * @return list<AuditEntry>
     */
    public function entriesOfClass(string $class, int $limit, int $offset = 0): array
    {
        $metadata = $this->em->getClassMetadata($class);
        $builder = $this->em->createQueryBuilder()->select('e')->from(AuditEntry::class, 'e');

        $conditions = [];
        foreach ([$metadata->getName(), ...$metadata->subClasses] as $i => $name) {
            $conditions[] = 'e.object LIKE :class'.$i;
            $builder->setParameter('class'.$i, addcslashes($name, '%_\\').': %');
        }

        return $this->query($builder
            ->where($builder->expr()->orX(...$conditions))
            ->orderBy('e.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit));
    }

    public function entry(int $id): ?AuditEntry
    {
        return $this->em->find(AuditEntry::class, $id);
    }

    /**
     * Who acted: the user, else the command, else the IP address.
     */
    public function author(AuditEntry $entry): ?string
    {
        $subject = $entry->getSubject();

        foreach (['user', 'command', 'ip'] as $key) {
            if (isset($subject[$key]) && \is_string($subject[$key]) && '' !== $subject[$key]) {
                return $subject[$key];
            }
        }

        return null;
    }

    /**
     * The state of the entity of an entry right after it (right before it for a delete).
     *
     * @return array<string, mixed>
     */
    public function stateAt(AuditEntry $revision): array
    {
        $entries = $this->query($this->em->createQueryBuilder()
            ->select('e')
            ->from(AuditEntry::class, 'e')
            ->where('e.object = :object')
            ->andWhere('e.id <= :revision')
            ->setParameter('object', $revision->getObject())
            ->setParameter('revision', $revision->getId())
            ->orderBy('e.id', 'ASC'));

        $state = [];
        foreach ($entries as $entry) {
            $state = array_merge($state, AuditAction::Delete->value === $entry->getAction() ? $entry->getDataOld() : $entry->getDataNew());
        }

        return $state;
    }

    /**
     * The entity of an entry as it was then, a new object that Doctrine does not manage. Fields and relations come
     * from the state at the revision; what cannot be restored from it (a relation of an older entry, a value of an
     * unknown type, a related entity deleted since) keeps the entity's current value, or stays empty.
     */
    public function objectAt(AuditEntry $revision): ?object
    {
        [$class, $ids] = $this->parseObject($revision->getObject());
        if (null === $class || $this->em->getMetadataFactory()->isTransient($class)) {
            return null;
        }

        $metadata = $this->em->getClassMetadata($class);
        $names = $metadata->getIdentifierFieldNames();
        $identifier = array_combine($names, \array_slice(array_pad($ids, \count($names), null), 0, \count($names)));
        $current = \in_array(null, $identifier, true) ? null : $this->em->find($class, $identifier);

        $object = $metadata->newInstance();
        if (null !== $current) {
            foreach ([...$metadata->getFieldNames(), ...$metadata->getAssociationNames()] as $name) {
                $this->set($metadata, $object, $name, $metadata->getFieldValue($current, $name));
            }
        }

        $state = $this->stateAt($revision);

        foreach ($metadata->getFieldNames() as $field) {
            if (\array_key_exists($field, $state)) {
                try {
                    $this->set($metadata, $object, $field, $this->restoreField($metadata, $field, $state[$field]));
                } catch (\Throwable) {
                    // an unknown type or a masked value: the current value stays
                }
            }
        }

        foreach ($metadata->getAssociationNames() as $name) {
            if (!\array_key_exists($name, $state)) {
                continue;
            }

            $target = $metadata->getAssociationTargetClass($name);

            if ($metadata->isCollectionValuedAssociation($name)) {
                $this->set($metadata, $object, $name, new ArrayCollection($this->entities($target, \is_array($state[$name]) ? $state[$name] : [])));
            } else {
                $entities = \is_array($state[$name]) ? $this->entities($target, [$state[$name]]) : [];
                $this->set($metadata, $object, $name, [] === $entities ? null : reset($entities));
            }
        }

        // the identifier, also for an entity that no longer exists
        foreach ($identifier as $field => $value) {
            if (null !== $value && !$metadata->hasAssociation($field)) {
                try {
                    $this->set($metadata, $object, $field, $this->restoreField($metadata, $field, $value));
                } catch (\Throwable) {
                }
            }
        }

        return $object;
    }

    /**
     * The differences between the states at two revisions of the same entity.
     *
     * @return array<string, array{old: mixed, new: mixed, same: bool}>
     */
    public function diff(AuditEntry $old, AuditEntry $new): array
    {
        $before = $this->stateAt($old);
        $after = $this->stateAt($new);

        $diff = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            $diff[$field] = ['old' => $before[$field] ?? null, 'new' => $after[$field] ?? null, 'same' => ($before[$field] ?? null) === ($after[$field] ?? null)];
        }

        return $diff;
    }

    /**
     * The fields of an entry with their values before and after, in a readable form: a relation as the text of the
     * related entity (loaded when the entry has none), or "<class> #<id>" when it no longer exists.
     *
     * @return list<array{field: string, old: string|list<string>|null, new: string|list<string>|null, hasOld: bool, hasNew: bool, changed: bool}>
     */
    public function changes(AuditEntry $entry): array
    {
        [$class] = $this->parseObject($entry->getObject());
        $metadata = null !== $class && !$this->em->getMetadataFactory()->isTransient($class) ? $this->em->getClassMetadata($class) : null;

        $old = $entry->getDataOld();
        $new = $entry->getDataNew();

        $changes = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $field) {
            $field = (string) $field;
            $changes[] = [
                'field' => $field,
                'old' => \array_key_exists($field, $old) ? $this->text($metadata, $field, $old[$field]) : null,
                'new' => \array_key_exists($field, $new) ? $this->text($metadata, $field, $new[$field]) : null,
                'hasOld' => \array_key_exists($field, $old),
                'hasNew' => \array_key_exists($field, $new),
                'changed' => \array_key_exists($field, $old) && \array_key_exists($field, $new) && $old[$field] !== $new[$field],
            ];
        }

        return $changes;
    }

    /**
     * A value of a subject or context in a readable form.
     */
    public function plain(mixed $value): ?string
    {
        return match (true) {
            null === $value => null,
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value) => (string) $value,
            default => json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '',
        };
    }

    /**
     * @param ClassMetadata<object>|null $metadata
     *
     * @return string|list<string>|null
     */
    private function text(?ClassMetadata $metadata, string $field, mixed $value): string|array|null
    {
        if (null !== $metadata && $metadata->hasAssociation($field) && (\is_array($value) || null === $value)) {
            $target = $metadata->getAssociationTargetClass($field);

            if ($metadata->isCollectionValuedAssociation($field)) {
                return array_map(fn (mixed $reference): string => $this->label($target, $reference), \is_array($value) ? array_values($value) : []);
            }

            return null === $value ? null : $this->label($target, $value);
        }

        return $this->plain($value);
    }

    /**
     * @param class-string $target
     */
    private function label(string $target, mixed $reference): string
    {
        if (!\is_array($reference)) {
            return $this->plain($reference) ?? ''; // a text of an older entry
        }

        if (isset($reference['label']) && \is_string($reference['label'])) {
            return $reference['label'];
        }

        $class = isset($reference['class']) && \is_string($reference['class']) && class_exists($reference['class']) ? $reference['class'] : $target;
        $entities = $this->entities($target, [$reference]);
        $entity = reset($entities);

        $short = substr(strrchr('\\'.$class, '\\') ?: $class, 1);

        return $entity instanceof \Stringable ? (string) $entity : $short.' #'.($this->plain($reference['id'] ?? null) ?? '?');
    }

    /**
     * The entities that still exist of a list of references, in their order.
     *
     * @param class-string $target
     * @param array<mixed> $references
     *
     * @return list<object>
     */
    private function entities(string $target, array $references): array
    {
        $entities = [];

        foreach ($references as $reference) {
            if (!\is_array($reference) || !isset($reference['id'])) {
                continue; // a text of an older entry or a masked value
            }

            $class = isset($reference['class']) && \is_string($reference['class']) && class_exists($reference['class']) ? $reference['class'] : $target;
            $entity = $this->em->find($class, $reference['id']);

            if (null !== $entity) {
                $entities[] = $entity;
            }
        }

        return $entities;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function restoreField(ClassMetadata $metadata, string $field, mixed $value): mixed
    {
        if (null === $value) {
            return null;
        }

        $enum = $this->enumOf($metadata, $field);
        if (null !== $enum) {
            if (is_subclass_of($enum, \BackedEnum::class) && (\is_int($value) || \is_string($value))) {
                return $enum::from($value);
            }

            return \is_string($value) ? \constant($enum.'::'.$value) : throw new \UnexpectedValueException('No enum case.');
        }

        $type = $metadata->getTypeOfField($field) ?? 'string';

        if (\is_string($value) && str_starts_with($type, 'date') && 'dateinterval' !== $type || \is_string($value) && str_starts_with($type, 'time')) {
            return str_ends_with($type, '_immutable') ? new \DateTimeImmutable($value) : new \DateTime($value);
        }

        if (\in_array($type, ['json', 'simple_array', 'array'], true)) {
            return $value;
        }

        return Type::getType($type)->convertToPHPValue($value, $this->em->getConnection()->getDatabasePlatform());
    }

    /**
     * The enum class of a field, read from the type of its property.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return class-string<\UnitEnum>|null
     */
    private function enumOf(ClassMetadata $metadata, string $field): ?string
    {
        for ($class = new \ReflectionClass($metadata->getName()); false !== $class; $class = $class->getParentClass()) {
            if ($class->hasProperty($field)) {
                $type = $class->getProperty($field)->getType();
                $name = $type instanceof \ReflectionNamedType ? $type->getName() : null;

                return null !== $name && enum_exists($name) ? $name : null;
            }
        }

        return null;
    }

    /**
     * Sets a value, unless the property's type does not allow it.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function set(ClassMetadata $metadata, object $object, string $name, mixed $value): void
    {
        try {
            $metadata->setFieldValue($object, $name, $value);
        } catch (\TypeError) {
            // for example null for a relation that must be set: the previous value stays
        }
    }

    /**
     * The class and the identifier values of "<class>: <identifier>".
     *
     * @return array{class-string|null, list<string>}
     */
    private function parseObject(?string $object): array
    {
        $position = null === $object ? false : strpos($object, ': ');
        if (null === $object || false === $position) {
            return [null, []];
        }

        $class = substr($object, 0, $position);

        return [class_exists($class) ? $class : null, explode(', ', substr($object, $position + 2))];
    }

    /**
     * @return list<AuditEntry>
     */
    private function query(QueryBuilder $builder): array
    {
        $result = $builder->getQuery()->getResult();

        return \is_array($result) ? array_values(array_filter($result, static fn (mixed $entry): bool => $entry instanceof AuditEntry)) : [];
    }
}
