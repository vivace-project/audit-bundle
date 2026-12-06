<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A file attached to an audit entry. Like the entry, it never changes once it is written.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'audit_entry_file')]
class AuditEntryFile
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AuditEntry::class, inversedBy: 'files')]
    private ?AuditEntry $entry;

    #[ORM\Column(type: 'string')]
    private string $path;

    // The MIME type cannot always be guessed.
    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $type;

    #[ORM\Column(type: 'blob', nullable: true)]
    private mixed $content;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'originated_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $originatedAt = null;

    public function __construct(AuditEntry $entry, string $path, ?string $type, mixed $content)
    {
        $this->entry = $entry;
        $this->path = $path;
        $this->type = $type;
        $this->content = $content;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEntry(): ?AuditEntry
    {
        return $this->entry;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    /**
     * The content as a string, or a stream when the database driver hands blobs back as streams.
     */
    public function getContent(): mixed
    {
        return $this->content;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getOriginatedAt(): ?\DateTimeImmutable
    {
        return $this->originatedAt;
    }
}
