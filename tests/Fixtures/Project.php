<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\Fixtures;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Vivace\AuditBundle\Model\AuditInterface;

/**
 * Fixture of FlushIntegrityTest, audited: a to-one relation and the kinds of collections whose rows a flush writes, a
 * ManyToMany of unaudited elements (members), one of audited elements (labels) and a OneToMany with orphan removal
 * (tasks). The collections can be replaced as a whole.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_project')]
class Project implements AuditInterface, \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Person::class)]
    private ?Person $lead = null;

    /** @var Collection<int, Person> */
    #[ORM\ManyToMany(targetEntity: Person::class)]
    #[ORM\JoinTable(name: 'test_project_member')]
    private Collection $members;

    /** @var Collection<int, Label> */
    #[ORM\ManyToMany(targetEntity: Label::class, cascade: ['persist'])]
    #[ORM\JoinTable(name: 'test_project_label')]
    private Collection $labels;

    /** @var Collection<int, Task> */
    #[ORM\OneToMany(mappedBy: 'project', targetEntity: Task::class, cascade: ['persist'], orphanRemoval: true)]
    private Collection $tasks;

    public function __construct(#[ORM\Column(type: 'string')] private string $name)
    {
        $this->members = new ArrayCollection();
        $this->labels = new ArrayCollection();
        $this->tasks = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getLead(): ?Person
    {
        return $this->lead;
    }

    public function setLead(?Person $lead): void
    {
        $this->lead = $lead;
    }

    /** @return Collection<int, Person> */
    public function getMembers(): Collection
    {
        return $this->members;
    }

    /** @param Collection<int, Person> $members */
    public function setMembers(Collection $members): void
    {
        $this->members = $members;
    }

    /** @return Collection<int, Label> */
    public function getLabels(): Collection
    {
        return $this->labels;
    }

    /** @param Collection<int, Label> $labels */
    public function setLabels(Collection $labels): void
    {
        $this->labels = $labels;
    }

    /** @return Collection<int, Task> */
    public function getTasks(): Collection
    {
        return $this->tasks;
    }

    /** @param Collection<int, Task> $tasks */
    public function setTasks(Collection $tasks): void
    {
        $this->tasks = $tasks;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
