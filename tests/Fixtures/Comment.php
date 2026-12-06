<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Vivace\AuditBundle\Model\AuditInterface;

/**
 * Child of the OneToMany on Article. The ManyToOne here is the owning side, so a change to the relation is tracked on
 * the Comment, not on Article's (inverse) comments collection.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_comment')]
class Comment implements AuditInterface, \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Article::class, inversedBy: 'comments')]
    private ?Article $article = null;

    public function __construct(#[ORM\Column(type: 'string')] private string $body)
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getArticle(): ?Article
    {
        return $this->article;
    }

    public function setArticle(?Article $article): self
    {
        $this->article = $article;

        return $this;
    }

    public function __toString(): string
    {
        return $this->body;
    }
}
