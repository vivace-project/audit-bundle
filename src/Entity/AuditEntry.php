<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Vivace\AuditBundle\Model\AuditAction;
use Vivace\AuditBundle\Repository\AuditEntryRepository;

/**
 * One recorded change or event. An entry never changes once it is written: it has no setters, and Doctrine treats it
 * as read-only, so a change to a loaded entry is never written back. Entries are only ever added, or removed as a
 * whole by vivace:audit:archive.
 *
 * Relations in the state before and after (dataOld, dataNew) are references: {"id": 17, "label": "Muster AG"}, a list
 * of them for a collection. "label" is the related entity's text when it was loaded at the time, "class" is only there
 * when the related entity's class differs from the mapped one. Entries written before references existed hold the
 * text of the related entity instead.
 */
#[ORM\Entity(repositoryClass: AuditEntryRepository::class, readOnly: true)]
#[ORM\Table(name: 'audit_entry')]
// An audit table grows monotonically; the common lookups are by affected object and by time.
#[ORM\Index(name: 'idx_audit_entry_object', columns: ['object'])]
#[ORM\Index(name: 'idx_audit_entry_created_at', columns: ['created_at'])]
class AuditEntry implements \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $subject;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $object;

    #[ORM\Column(type: 'string', nullable: false)]
    private string $action;

    // The columns of context and data stay nullable for existing schemas; the getters always hand back an array.
    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $context;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $dataOld;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $dataNew;

    /**
     * @var Collection<int, AuditEntryFile>
     */
    #[ORM\OneToMany(mappedBy: 'entry', targetEntity: AuditEntryFile::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $files;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'originated_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $originatedAt;

    /**
     * @param array<string, mixed>    $subject      who acted, see Model\AuditSubjectInterface
     * @param string|null             $object       the affected object, "<class>: <identifier>" for an entity
     * @param array<string, mixed>    $context      additional data, such as a header named by #[AuditContextHeader]
     * @param array<string, mixed>    $dataOld      the state before the change
     * @param array<string, mixed>    $dataNew      the state after the change
     * @param \DateTimeImmutable|null $originatedAt when the event happened, if that differs from when it is recorded
     */
    public function __construct(
        array $subject,
        ?string $object,
        AuditAction|string $action,
        array $context = [],
        array $dataOld = [],
        array $dataNew = [],
        ?\DateTimeImmutable $originatedAt = null,
    ) {
        $this->subject = $subject;
        $this->object = $object;
        $this->action = $action instanceof AuditAction ? $action->value : $action;
        $this->context = $context;
        $this->dataOld = $dataOld;
        $this->dataNew = $dataNew;
        $this->originatedAt = $originatedAt;
        $this->createdAt = new \DateTimeImmutable();
        $this->files = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSubject(): array
    {
        return $this->subject;
    }

    public function getObject(): ?string
    {
        return $this->object;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDataOld(): array
    {
        return $this->dataOld ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDataNew(): array
    {
        return $this->dataNew ?? [];
    }

    /**
     * @return Collection<int, AuditEntryFile>
     */
    public function getFiles(): Collection
    {
        return $this->files;
    }

    /**
     * @internal Use AuditService::addFile(), before the entry is flushed
     */
    public function addFile(AuditEntryFile $file): void
    {
        if (!$this->files->contains($file)) {
            $this->files->add($file);
        }
    }

    /**
     * When the entry was recorded.
     */
    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * When the event happened, for an entry recorded by hand later than that; null otherwise.
     */
    public function getOriginatedAt(): ?\DateTimeImmutable
    {
        return $this->originatedAt;
    }

    public function __toString(): string
    {
        return (string) $this->id;
    }
}
