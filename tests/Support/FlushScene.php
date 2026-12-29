<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\Support;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Vivace\AuditBundle\Tests\Fixtures\Board;
use Vivace\AuditBundle\Tests\Fixtures\Card;
use Vivace\AuditBundle\Tests\Fixtures\Label;
use Vivace\AuditBundle\Tests\Fixtures\Person;
use Vivace\AuditBundle\Tests\Fixtures\Project;
use Vivace\AuditBundle\Tests\Fixtures\Task;

/**
 * The data of the scenarios of FlushIntegrityTest in one entity manager. The scenarios find everything by its name, so
 * that a scenario does the same in the entity manager with the audit listener and in the one without.
 *
 * The seed: the persons Ada, Bob, Cy and Dee; the labels red, green and blue; the audited project "Existing" with the
 * lead Ada, the members Ada and Bob, the labels red and green and the tasks T1 and T2; the audited project "Other"
 * without relations; the task "Loose" of no project; the board "Existing" with the members Ada and Bob and the cards
 * C1 and C2; the card "Loose" of no board.
 */
final class FlushScene
{
    public function __construct(public readonly EntityManagerInterface $em)
    {
    }

    public static function seed(EntityManagerInterface $em): void
    {
        [$ada, $bob] = $persons = array_map(static fn (string $name): Person => new Person($name), ['Ada', 'Bob', 'Cy', 'Dee']);
        [$red, $green] = $labels = array_map(static fn (string $name): Label => new Label($name), ['red', 'green', 'blue']);

        $project = new Project('Existing');
        $project->setLead($ada);
        $project->setMembers(new ArrayCollection([$ada, $bob]));
        $project->setLabels(new ArrayCollection([$red, $green]));
        foreach (['T1', 'T2'] as $title) {
            $task = new Task($title);
            $task->setProject($project);
            $project->getTasks()->add($task);
        }

        $board = new Board('Existing');
        $board->setMembers(new ArrayCollection([$ada, $bob]));
        foreach (['C1', 'C2'] as $title) {
            $card = new Card($title);
            $card->setBoard($board);
            $board->getCards()->add($card);
        }

        foreach ([...$persons, ...$labels, $project, new Project('Other'), new Task('Loose'), $board, new Card('Loose')] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
    }

    public function project(string $name): Project
    {
        return $this->find(Project::class, ['name' => $name]);
    }

    public function board(string $name): Board
    {
        return $this->find(Board::class, ['name' => $name]);
    }

    public function person(string $name): Person
    {
        return $this->find(Person::class, ['name' => $name]);
    }

    public function label(string $name): Label
    {
        return $this->find(Label::class, ['name' => $name]);
    }

    public function task(string $title): Task
    {
        return $this->find(Task::class, ['title' => $title]);
    }

    public function card(string $title): Card
    {
        return $this->find(Card::class, ['title' => $title]);
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    public function persist(object $entity): object
    {
        $this->em->persist($entity);

        return $entity;
    }

    /**
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $criteria
     *
     * @return T
     */
    private function find(string $class, array $criteria): object
    {
        return $this->em->getRepository($class)->findOneBy($criteria) ?? throw new \LogicException(\sprintf('No %s with %s.', $class, json_encode($criteria)));
    }
}
