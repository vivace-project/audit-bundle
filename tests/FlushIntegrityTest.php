<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Entity\AuditEntryFile;
use Vivace\AuditBundle\EventListener\AuditDoctrineListener;
use Vivace\AuditBundle\Model\AuditInterface;
use Vivace\AuditBundle\Service\AuditService;
use Vivace\AuditBundle\Tests\Fixtures\Board;
use Vivace\AuditBundle\Tests\Fixtures\Card;
use Vivace\AuditBundle\Tests\Fixtures\Label;
use Vivace\AuditBundle\Tests\Fixtures\Person;
use Vivace\AuditBundle\Tests\Fixtures\Project;
use Vivace\AuditBundle\Tests\Fixtures\Task;
use Vivace\AuditBundle\Tests\Support\FlushScene;
use Vivace\AuditBundle\Tests\Support\TestEntityManager;

/**
 * Auditing must not change what a flush writes. Every scenario runs on two entity managers with the same data (see
 * FlushScene), one with the audit listener and one without, and the tables of the application must end up the same,
 * row for row. The audit table must then hold a create entry for every audited entity the flushes inserted, a delete
 * entry for every one they removed, no reference without an identifier, and in the latest entry of a project and of a
 * task the relations their rows hold.
 *
 * The scenarios combine the kinds of collections whose rows Doctrine writes itself (ManyToMany of an audited and of an
 * unaudited owner, of unaudited and of audited elements, OneToMany with orphan removal), changed in every way, with
 * what else a flush may do at the same time: create, change and delete other entities. Each runs on entities that are
 * loaded since the seed and on entities read from the database again, with collections that are not loaded.
 */
final class FlushIntegrityTest extends TestCase
{
    /**
     * @return iterable<string, array{list<\Closure(FlushScene): void>, bool}>
     */
    public static function provideAuditingChangesNothingAFlushWritesCases(): iterable
    {
        foreach (self::changes() as $change => $apply) {
            foreach (self::companions() as $companion => $alongside) {
                foreach (['loaded' => false, 'read again' => true] as $state => $readAgain) {
                    $flush = static function (FlushScene $scene) use ($apply, $alongside): void {
                        $apply($scene);
                        $alongside($scene);
                    };

                    yield \sprintf('%s, %s, %s', $change, $companion, $state) => [[$flush], $readAgain];
                }
            }
        }
    }

    /**
     * @param list<\Closure(FlushScene): void> $flushes
     */
    #[DataProvider('provideAuditingChangesNothingAFlushWritesCases')]
    public function testAuditingChangesNothingAFlushWrites(array $flushes, bool $readAgain): void
    {
        $this->assertAuditingChangesNothing($flushes, $readAgain);
    }

    public function testAuditingChangesNothingInASeriesOfFlushes(): void
    {
        $this->assertAuditingChangesNothing(self::series(), false);
    }

    public function testAuditingChangesNothingInASeriesOfFlushesWithTheEntityManagerClearedBetween(): void
    {
        $this->assertAuditingChangesNothing(self::series(), true, clearBetween: true);
    }

    public function testAuditingChangesNothingInASeriesOfFlushesInsideTransactions(): void
    {
        $this->assertAuditingChangesNothing(self::series(), false, inTransaction: true);
    }

    /**
     * A flush that fails after the insert of an audited entity rolls back the insert, and must not leave its create
     * entry behind, neither in its own transaction nor for the next flush in the same process, such as the next message
     * of a worker, which gets a new entity manager with the same listener.
     */
    public function testAFailedFlushLeavesNoCreateEntryBehind(): void
    {
        $first = TestEntityManager::withoutAudit();
        // what the services of an application hold: the entity manager of the moment, renewed after a failure
        $current = new class($first) extends EntityManagerDecorator {
            public function renew(EntityManagerInterface $em): void
            {
                $this->wrapped = $em;
            }
        };
        $listener = new AuditDoctrineListener(new AuditService($current), TestEntityManager::subjects('tester'));
        $listener->register($first);

        FlushScene::seed($first);
        $scene = new FlushScene($first);
        $connection = $first->getConnection();
        $this->clearAuditTable($first);

        // a row written past Doctrine, so that adding Cy to the members fails on the key of the join table, after the
        // insert of the new project
        $connection->insert('test_project_member', ['project_id' => $scene->project('Existing')->getId(), 'person_id' => $scene->person('Cy')->getId()]);
        $scene->persist(new Project('Doomed'));
        $scene->project('Existing')->getMembers()->add($scene->person('Cy'));

        try {
            $first->flush();
            self::fail('The flush must fail on the key of the join table.');
        } catch (UniqueConstraintViolationException) {
        }

        self::assertSame([], $connection->fetchFirstColumn("SELECT id FROM test_project WHERE name = 'Doomed'"));
        self::assertSame([], $this->entries($first));

        $second = new EntityManager($connection, $first->getConfiguration());
        $current->renew($second);
        $listener->register($second);
        $second->persist(new Person('Eve'));
        $second->flush();

        self::assertSame([], $this->entries($second));
    }

    /**
     * The create entries of a flush are part of its transaction: rolled back with it, they are gone with the records.
     */
    public function testTheCreateEntriesOfAFlushAreRolledBackWithItsTransaction(): void
    {
        $em = TestEntityManager::create();
        $connection = $em->getConnection();

        $connection->beginTransaction();
        $em->persist(new Project('Undone'));
        $em->flush();
        self::assertCount(1, $this->entries($em));
        $connection->rollBack();

        self::assertSame([], $connection->fetchFirstColumn('SELECT id FROM test_project'));
        self::assertSame([], $this->entries($em));
    }

    /**
     * The ways the collections of the seed change, and the changes of the audited project itself.
     *
     * @return iterable<string, \Closure(FlushScene): void>
     */
    private static function changes(): iterable
    {
        foreach (self::collections() as $name => [$get, $set, $held, $outside, $new, $link]) {
            yield "an element added to $name" => static function (FlushScene $scene) use ($get, $outside, $link): void {
                $element = $outside($scene);
                $link($scene, $element, true);
                $get($scene)->add($element);
            };
            yield "a new element added to $name" => static function (FlushScene $scene) use ($get, $new, $link): void {
                $element = $new($scene);
                $link($scene, $element, true);
                $get($scene)->add($element);
            };
            yield "an element removed from $name" => static function (FlushScene $scene) use ($get, $held, $link): void {
                [$element] = $held($scene);
                $get($scene)->removeElement($element);
                $link($scene, $element, false);
            };
            yield "$name replaced with the same elements" => static function (FlushScene $scene) use ($set, $held): void {
                $set($scene, $held($scene));
            };
            yield "$name replaced with other elements" => static function (FlushScene $scene) use ($set, $held, $outside, $link): void {
                [$dropped, $kept] = $held($scene);
                $added = $outside($scene);
                $link($scene, $dropped, false);
                $link($scene, $added, true);
                $set($scene, [$kept, $added]);
            };
            yield "$name replaced with a new element" => static function (FlushScene $scene) use ($set, $held, $new, $link): void {
                foreach ($held($scene) as $element) {
                    $link($scene, $element, false);
                }
                $element = $new($scene);
                $link($scene, $element, true);
                $set($scene, [$element]);
            };
            yield "$name replaced with an empty collection" => static function (FlushScene $scene) use ($set, $held, $link): void {
                foreach ($held($scene) as $element) {
                    $link($scene, $element, false);
                }
                $set($scene, []);
            };
            yield "$name cleared" => static function (FlushScene $scene) use ($get, $held, $link): void {
                foreach ($held($scene) as $element) {
                    $link($scene, $element, false);
                }
                $get($scene)->clear();
            };
            yield "$name cleared and refilled with an element it held" => static function (FlushScene $scene) use ($get, $held, $link): void {
                [$dropped, $kept] = $held($scene);
                $link($scene, $dropped, false);
                $get($scene)->clear();
                $get($scene)->add($kept);
            };
            yield "$name cleared and refilled with a new element" => static function (FlushScene $scene) use ($get, $held, $new, $link): void {
                foreach ($held($scene) as $element) {
                    $link($scene, $element, false);
                }
                $get($scene)->clear();
                $element = $new($scene);
                $link($scene, $element, true);
                $get($scene)->add($element);
            };
        }

        yield 'the lead of the audited project changed' => static fn (FlushScene $scene) => $scene->project('Existing')->setLead($scene->person('Cy'));
        yield 'the lead of the audited project set to a new person' => static fn (FlushScene $scene) => $scene->project('Existing')->setLead($scene->persist(new Person('Eve')));
        yield 'the lead of the audited project removed' => static fn (FlushScene $scene) => $scene->project('Existing')->setLead(null);
        yield 'the audited project renamed' => static fn (FlushScene $scene) => $scene->project('Existing')->setName('Renamed');
        yield 'the audited project deleted' => static fn (FlushScene $scene) => $scene->em->remove($scene->project('Existing'));
        yield 'an audited task moved to the other project' => static fn (FlushScene $scene) => $scene->task('T1')->setProject($scene->project('Other'));
        yield 'an unaudited card deleted' => static fn (FlushScene $scene) => $scene->em->remove($scene->card('Loose'));
    }

    /**
     * Per collection: read it, replace it, the elements it holds (two), an element it does not hold, a new element and
     * how an element joins or leaves it on the owning side (only the OneToMany needs that).
     *
     * @return iterable<string, array{
     *     \Closure(FlushScene): Collection<int, object>,
     *     \Closure(FlushScene, list<object>): void,
     *     \Closure(FlushScene): list<object>,
     *     \Closure(FlushScene): object,
     *     \Closure(FlushScene): object,
     *     \Closure(FlushScene, object, bool): void,
     * }>
     */
    private static function collections(): iterable
    {
        $noLink = static function (): void {
        };

        yield 'the members of the audited project' => [
            static fn (FlushScene $scene): Collection => $scene->project('Existing')->getMembers(),
            static fn (FlushScene $scene, array $elements) => $scene->project('Existing')->setMembers(new ArrayCollection($elements)),
            static fn (FlushScene $scene): array => [$scene->person('Ada'), $scene->person('Bob')],
            static fn (FlushScene $scene): object => $scene->person('Cy'),
            static fn (FlushScene $scene): object => $scene->persist(new Person('Eve')),
            $noLink,
        ];
        // audited elements, new ones persisted by cascade
        yield 'the labels of the audited project' => [
            static fn (FlushScene $scene): Collection => $scene->project('Existing')->getLabels(),
            static fn (FlushScene $scene, array $elements) => $scene->project('Existing')->setLabels(new ArrayCollection($elements)),
            static fn (FlushScene $scene): array => [$scene->label('red'), $scene->label('green')],
            static fn (FlushScene $scene): object => $scene->label('blue'),
            static fn (FlushScene $scene): object => new Label('violet'),
            $noLink,
        ];
        yield 'the members of the unaudited board' => [
            static fn (FlushScene $scene): Collection => $scene->board('Existing')->getMembers(),
            static fn (FlushScene $scene, array $elements) => $scene->board('Existing')->setMembers(new ArrayCollection($elements)),
            static fn (FlushScene $scene): array => [$scene->person('Ada'), $scene->person('Bob')],
            static fn (FlushScene $scene): object => $scene->person('Cy'),
            static fn (FlushScene $scene): object => $scene->persist(new Person('Eve')),
            $noLink,
        ];
        // audited children, new ones persisted by cascade
        yield 'the tasks of the audited project, which removes its orphans' => [
            static fn (FlushScene $scene): Collection => $scene->project('Existing')->getTasks(),
            static fn (FlushScene $scene, array $elements) => $scene->project('Existing')->setTasks(new ArrayCollection($elements)),
            static fn (FlushScene $scene): array => [$scene->task('T1'), $scene->task('T2')],
            static fn (FlushScene $scene): object => $scene->task('Loose'),
            static fn (FlushScene $scene): object => new Task('T3'),
            static function (FlushScene $scene, object $task, bool $joins): void {
                \assert($task instanceof Task);
                $task->setProject($joins ? $scene->project('Existing') : null);
            },
        ];
        yield 'the cards of the unaudited board, which removes its orphans' => [
            static fn (FlushScene $scene): Collection => $scene->board('Existing')->getCards(),
            static fn (FlushScene $scene, array $elements) => $scene->board('Existing')->setCards(new ArrayCollection($elements)),
            static fn (FlushScene $scene): array => [$scene->card('C1'), $scene->card('C2')],
            static fn (FlushScene $scene): object => $scene->card('Loose'),
            static fn (FlushScene $scene): object => new Card('C3'),
            static function (FlushScene $scene, object $card, bool $joins): void {
                \assert($card instanceof Card);
                $card->setBoard($joins ? $scene->board('Existing') : null);
            },
        ];
    }

    /**
     * What else a flush does next to a change.
     *
     * @return iterable<string, \Closure(FlushScene): void>
     */
    private static function companions(): iterable
    {
        yield 'nothing else' => static function (): void {
        };
        yield 'with an audited project created' => static function (FlushScene $scene): void {
            $scene->persist(new Project('New'));
        };
        yield 'with an audited project created with relations' => static function (FlushScene $scene): void {
            $project = new Project('New');
            $project->setLead($scene->person('Dee'));
            $project->setMembers(new ArrayCollection([$scene->person('Dee')]));
            $project->setLabels(new ArrayCollection([$scene->label('blue'), new Label('white')]));
            $task = new Task('N1');
            $task->setProject($project);
            $project->setTasks(new ArrayCollection([$task]));
            $scene->persist($project);
        };
        yield 'with an unaudited board created' => static function (FlushScene $scene): void {
            $scene->persist(new Board('New'));
        };
        yield 'with an audited task of the project created' => static function (FlushScene $scene): void {
            $task = new Task('Extra');
            $task->setProject($scene->project('Existing'));
            $scene->persist($task);
        };
        yield 'with the other audited project renamed' => static fn (FlushScene $scene) => $scene->project('Other')->setName('Renamed');
        yield 'with the other audited project deleted' => static fn (FlushScene $scene) => $scene->em->remove($scene->project('Other'));
    }

    /**
     * Flushes one after the other, each changing collections next to a create, also of what an earlier one created.
     *
     * @return list<\Closure(FlushScene): void>
     */
    private static function series(): array
    {
        return [
            static function (FlushScene $scene): void {
                $scene->project('Existing')->setMembers(new ArrayCollection([$scene->person('Cy')]));
                $scene->persist(new Project('New'));
            },
            static function (FlushScene $scene): void {
                $labels = $scene->project('Existing')->getLabels();
                $labels->clear();
                $labels->add(new Label('violet'));
                $scene->project('New')->setLead($scene->person('Dee'));
                $scene->project('New')->setMembers(new ArrayCollection([$scene->person('Ada'), $scene->person('Bob')]));
            },
            static function (FlushScene $scene): void {
                $task = new Task('T3');
                $task->setProject($scene->project('Existing'));
                $scene->project('Existing')->setTasks(new ArrayCollection([$task]));
                $scene->persist(new Board('New'));
            },
            static function (FlushScene $scene): void {
                $scene->board('Existing')->getCards()->clear();
                $scene->board('New')->setMembers(new ArrayCollection([$scene->person('Ada')]));
                $scene->project('New')->getMembers()->clear();
                $scene->persist(new Project('Third'));
            },
            static function (FlushScene $scene): void {
                $scene->em->remove($scene->project('Other'));
                $scene->project('Existing')->getMembers()->clear();
                $scene->project('New')->getMembers()->add($scene->person('Bob'));
                $scene->project('Third')->setLabels(new ArrayCollection([$scene->label('green')]));
            },
        ];
    }

    /**
     * @param list<\Closure(FlushScene): void> $flushes
     */
    private function assertAuditingChangesNothing(array $flushes, bool $readAgain, bool $clearBetween = false, bool $inTransaction = false): void
    {
        $plain = TestEntityManager::withoutAudit();
        $audited = TestEntityManager::create();

        foreach ([$plain, $audited] as $em) {
            FlushScene::seed($em);
            if ($readAgain) {
                $em->clear();
            }
        }
        $this->clearAuditTable($audited);
        $before = $this->relationsOfProjects($audited);
        $expected = $this->trackAuditedEntities($audited);

        foreach ($flushes as $number => $flush) {
            $outcome = $this->flush($plain, $flush, $inTransaction);
            self::assertSame($outcome, $this->flush($audited, $flush, $inTransaction), 'The flush succeeds or fails the same with auditing.');

            // Doctrine refuses the scenario on its own
            if (null !== $outcome) {
                return;
            }

            self::assertSame($this->tables($plain), $this->tables($audited), \sprintf('The tables of the application after flush %d.', $number + 1));

            if ($clearBetween) {
                $plain->clear();
                $audited->clear();
            }
        }

        $this->assertEntries($audited, $expected, $before);
    }

    /**
     * Runs the changes of one flush and the flush; the class of the exception when it fails.
     *
     * @param \Closure(FlushScene): void $flush
     */
    private function flush(EntityManagerInterface $em, \Closure $flush, bool $inTransaction): ?string
    {
        $work = static function () use ($em, $flush): void {
            $flush(new FlushScene($em));
            $em->flush();
        };

        try {
            $inTransaction ? $em->wrapInTransaction($work) : $work();
        } catch (\Throwable $exception) {
            return $exception::class;
        }

        return null;
    }

    /**
     * The rows of every table of the application, the audit tables left out.
     *
     * @return array<string, list<string>>
     */
    private function tables(EntityManagerInterface $em): array
    {
        $connection = $em->getConnection();
        $audit = [$em->getClassMetadata(AuditEntry::class)->getTableName(), $em->getClassMetadata(AuditEntryFile::class)->getTableName()];
        $tables = [];

        foreach ($connection->createSchemaManager()->listTableNames() as $table) {
            if (\in_array($table, $audit, true)) {
                continue;
            }

            $rows = array_map(static fn (array $row): string => json_encode($row, \JSON_THROW_ON_ERROR), $connection->fetchAllAssociative('SELECT * FROM '.$table));
            sort($rows);
            $tables[$table] = $rows;
        }

        ksort($tables);

        return $tables;
    }

    /**
     * The audited entities the flushes insert and remove, named as the entries name them.
     *
     * @return \ArrayObject<string, list<string>>
     */
    private function trackAuditedEntities(EntityManagerInterface $em): \ArrayObject
    {
        /** @var \ArrayObject<string, list<string>> $tracked */
        $tracked = new \ArrayObject(['create' => [], 'delete' => []]);
        $name = static function (EntityManagerInterface $em, object $entity): string {
            $metadata = $em->getClassMetadata($entity::class);

            return $metadata->getName().': '.implode(', ', $metadata->getIdentifierValues($entity));
        };

        $em->getEventManager()->addEventListener([Events::postPersist, Events::preRemove], new class($tracked, $name) {
            /**
             * @param \ArrayObject<string, list<string>>               $tracked
             * @param \Closure(EntityManagerInterface, object): string $name
             */
            public function __construct(private readonly \ArrayObject $tracked, private readonly \Closure $name)
            {
            }

            public function postPersist(PostPersistEventArgs $args): void
            {
                $this->track('create', $args->getObjectManager(), $args->getObject());
            }

            // before the delete: Doctrine forgets the identifier of a removed entity
            public function preRemove(PreRemoveEventArgs $args): void
            {
                $this->track('delete', $args->getObjectManager(), $args->getObject());
            }

            private function track(string $action, EntityManagerInterface $em, object $entity): void
            {
                if ($entity instanceof AuditInterface && null !== $em->getUnitOfWork()->getSingleIdentifierValue($entity)) {
                    $this->tracked[$action] = [...$this->tracked[$action], ($this->name)($em, $entity)];
                }
            }
        });

        return $tracked;
    }

    /**
     * @param \ArrayObject<string, list<string>>                                              $expected
     * @param array<string, array{name: string, members: list<string>, labels: list<string>}> $before
     */
    private function assertEntries(EntityManagerInterface $em, \ArrayObject $expected, array $before): void
    {
        $entries = $this->entries($em);

        foreach (['create', 'delete'] as $action) {
            $objects = array_values(array_map(static fn (array $entry): ?string => $entry['object'], array_filter($entries, static fn (array $entry): bool => $action === $entry['action'])));
            $tracked = $expected[$action];
            sort($objects);
            sort($tracked);
            self::assertSame($tracked, $objects, \sprintf('One %s entry per audited entity.', $action));
        }

        $latest = [];
        foreach ($entries as $entry) {
            self::assertFalse($this->hasReferenceWithoutIdentifier($entry['dataNew']), \sprintf('A reference of the entry of %s without identifier.', $entry['object']));
            $latest[(string) $entry['object']] = $entry['dataNew'];
        }

        // the latest entry of a project holds the elements of its collections, the latest of a task its project
        foreach ($this->relationsOfProjects($em) as $id => $relations) {
            $dataNew = $latest[Project::class.': '.$id] ?? null;

            if ('Existing' === $relations['name'] && $relations !== $before[$id]) {
                self::assertNotNull($dataNew, 'An entry for the changed project.');
            }

            if (null !== $dataNew) {
                self::assertSame($relations['members'], $this->identifiers($dataNew['members'] ?? []), \sprintf('The members in the entry of project %s.', $relations['name']));
                self::assertSame($relations['labels'], $this->identifiers($dataNew['labels'] ?? []), \sprintf('The labels in the entry of project %s.', $relations['name']));
            }
        }

        foreach ($em->getConnection()->fetchAllKeyValue('SELECT id, project_id FROM test_task') as $id => $project) {
            $dataNew = $latest[Task::class.': '.$id] ?? null;

            if (null !== $dataNew) {
                $reference = $dataNew['project'] ?? null;
                self::assertSame(null === $project ? null : (string) $project, \is_array($reference) ? (string) $reference['id'] : null, \sprintf('The project in the entry of task %s.', $id));
            }
        }
    }

    /**
     * Per project its name and the identifiers of its members and labels, from the database.
     *
     * @return array<string, array{name: string, members: list<string>, labels: list<string>}>
     */
    private function relationsOfProjects(EntityManagerInterface $em): array
    {
        $connection = $em->getConnection();
        $relations = [];

        foreach ($connection->fetchAllKeyValue('SELECT id, name FROM test_project') as $id => $name) {
            $relations[(string) $id] = [
                'name' => (string) $name,
                'members' => $this->sorted($connection->fetchFirstColumn('SELECT person_id FROM test_project_member WHERE project_id = ?', [$id])),
                'labels' => $this->sorted($connection->fetchFirstColumn('SELECT label_id FROM test_project_label WHERE project_id = ?', [$id])),
            ];
        }

        return $relations;
    }

    /**
     * @param mixed $references a list of references as an entry stores them
     *
     * @return list<string>
     */
    private function identifiers(mixed $references): array
    {
        self::assertIsArray($references);

        return $this->sorted(array_map(static fn (mixed $reference): mixed => \is_array($reference) ? $reference['id'] : $reference, $references));
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $values = array_map(static fn (mixed $value): string => (string) $value, array_values($values));
        sort($values);

        return $values;
    }

    /**
     * @param array<mixed> $data
     */
    private function hasReferenceWithoutIdentifier(array $data): bool
    {
        if (\array_key_exists('id', $data) && null === $data['id']) {
            return true;
        }

        foreach ($data as $value) {
            if (\is_array($value) && $this->hasReferenceWithoutIdentifier($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The entries as the database holds them, in their order.
     *
     * @return list<array{action: string, object: ?string, dataNew: array<string, mixed>}>
     */
    private function entries(EntityManagerInterface $em): array
    {
        $metadata = $em->getClassMetadata(AuditEntry::class);
        $rows = $em->getConnection()->fetchAllAssociative(\sprintf(
            'SELECT %s AS action, %s AS object, %s AS data_new FROM %s ORDER BY %s',
            $metadata->getColumnName('action'),
            $metadata->getColumnName('object'),
            $metadata->getColumnName('dataNew'),
            $metadata->getTableName(),
            $metadata->getSingleIdentifierColumnName(),
        ));

        return array_map(static fn (array $row): array => [
            'action' => (string) $row['action'],
            'object' => null === $row['object'] ? null : (string) $row['object'],
            'dataNew' => \is_string($row['data_new']) ? json_decode($row['data_new'], true, flags: \JSON_THROW_ON_ERROR) : [],
        ], $rows);
    }

    private function clearAuditTable(EntityManagerInterface $em): void
    {
        $em->getConnection()->executeStatement('DELETE FROM '.$em->getClassMetadata(AuditEntry::class)->getTableName());
    }
}
