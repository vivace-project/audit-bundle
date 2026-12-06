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
use Vivace\AuditBundle\Attribute\AuditIgnore;
use Vivace\AuditBundle\Attribute\AuditMask;
use Vivace\AuditBundle\Model\AuditInterface;

#[ORM\Entity]
#[ORM\Table(name: 'test_article')]
class Article implements AuditInterface, \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string')]
    private string $title;

    #[ORM\Column(type: 'string', enumType: ArticleStatus::class)]
    private ArticleStatus $status = ArticleStatus::Draft;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    #[AuditIgnore]
    private ?\DateTime $lastSeen = null;

    #[ORM\Column(type: 'string', nullable: true)]
    #[AuditMask]
    private ?string $secret = null;

    #[ORM\ManyToOne(targetEntity: Category::class)]
    private ?Category $category = null;

    /**
     * Owning side of the ManyToMany: this is the collection whose changes the audit listener must catch.
     *
     * @var Collection<int, Tag>
     */
    #[ORM\ManyToMany(targetEntity: Tag::class)]
    #[ORM\JoinTable(name: 'test_article_tag')]
    private Collection $tags;

    /**
     * Inverse side of a OneToMany (owning side is Comment::$article). Doctrine does not track changes here.
     *
     * @var Collection<int, Comment>
     */
    #[ORM\OneToMany(mappedBy: 'article', targetEntity: Comment::class)]
    private Collection $comments;

    public function __construct(string $title)
    {
        $this->title = $title;
        $this->tags = new ArrayCollection();
        $this->comments = new ArrayCollection();
    }

    public function getStatus(): ArticleStatus
    {
        return $this->status;
    }

    public function publish(\DateTimeImmutable $at): self
    {
        $this->status = ArticleStatus::Published;
        $this->publishedAt = $at;

        return $this;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getLastSeen(): ?\DateTime
    {
        return $this->lastSeen;
    }

    public function setLastSeen(?\DateTime $lastSeen): self
    {
        $this->lastSeen = $lastSeen;

        return $this;
    }

    public function getSecret(): ?string
    {
        return $this->secret;
    }

    public function setSecret(?string $secret): self
    {
        $this->secret = $secret;

        return $this;
    }

    /**
     * @return Collection<int, Tag>
     */
    public function getTags(): Collection
    {
        return $this->tags;
    }

    public function setTags(Collection $tags): self
    {
        $this->tags = $tags;

        return $this;
    }

    public function addTag(Tag $tag): self
    {
        if (!$this->tags->contains($tag)) {
            $this->tags->add($tag);
        }

        return $this;
    }

    public function removeTag(Tag $tag): self
    {
        $this->tags->removeElement($tag);

        return $this;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function setCategory(?Category $category): self
    {
        $this->category = $category;

        return $this;
    }

    /**
     * @return Collection<int, Comment>
     */
    public function getComments(): Collection
    {
        return $this->comments;
    }

    public function addComment(Comment $comment): self
    {
        if (!$this->comments->contains($comment)) {
            $this->comments->add($comment);
            $comment->setArticle($this);
        }

        return $this;
    }

    public function __toString(): string
    {
        return $this->title;
    }
}
