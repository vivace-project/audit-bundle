<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Model\AuditAction;
use Vivace\AuditBundle\Service\AuditHistory;
use Vivace\AuditBundle\Tests\Fixtures\Article;
use Vivace\AuditBundle\Tests\Fixtures\ArticleStatus;
use Vivace\AuditBundle\Tests\Fixtures\Category;
use Vivace\AuditBundle\Tests\Fixtures\Tag;
use Vivace\AuditBundle\Tests\Support\TestEntityManager;

final class AuditHistoryTest extends TestCase
{
    private EntityManagerInterface $em;

    private AuditHistory $history;

    protected function setUp(): void
    {
        $this->em = TestEntityManager::create();
        $this->history = new AuditHistory($this->em);
    }

    public function testEveryRevisionGivesTheObjectAsItWasThen(): void
    {
        [$news, $sports] = [new Category('news'), new Category('sports')];
        [$x, $y] = [new Tag('x'), new Tag('y')];
        foreach ([$news, $sports, $x, $y] as $entity) {
            $this->em->persist($entity);
        }
        $article = new Article('Draft');
        $article->setCategory($news);
        $article->addTag($x);
        $this->em->persist($article);
        $this->em->flush();

        $article->setTitle('Published');
        $article->publish(new \DateTimeImmutable('2026-12-01 10:30:00'));
        $this->em->flush();

        $article->setCategory($sports);
        $article->addTag($y);
        $this->em->flush();

        $revisions = array_reverse($this->history->entries(Article::class, [(string) $article->getId()]));
        self::assertCount(3, $revisions);

        $first = $this->history->objectAt($revisions[0]);
        self::assertInstanceOf(Article::class, $first);
        self::assertSame('Draft', $first->getTitle());
        self::assertSame(ArticleStatus::Draft, $first->getStatus());
        self::assertNull($first->getPublishedAt());
        self::assertSame($news, $first->getCategory());
        self::assertSame([$x], $first->getTags()->toArray());

        $second = $this->history->objectAt($revisions[1]);
        self::assertInstanceOf(Article::class, $second);
        self::assertSame('Published', $second->getTitle());
        self::assertSame(ArticleStatus::Published, $second->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:30:00'), $second->getPublishedAt());
        self::assertSame($news, $second->getCategory());

        $third = $this->history->objectAt($revisions[2]);
        self::assertInstanceOf(Article::class, $third);
        self::assertSame($sports, $third->getCategory());
        self::assertSame([$x, $y], $third->getTags()->toArray());
        self::assertSame($article->getId(), $third->getId());

        self::assertFalse($this->em->contains($first), 'a restored object is not managed');
    }

    /**
     * Entries written before references held the text of related entities, and an entry of a changed collection only
     * that collection. The state at a revision still has every field; the relations of such entries stay empty.
     */
    public function testOlderEntriesGiveTheFieldsWithoutTheirRelations(): void
    {
        $article = new Article('Today');
        $this->em->persist($article);
        $this->em->flush();
        $object = Article::class.': '.$article->getId();
        $this->em->createQuery('DELETE FROM '.AuditEntry::class.' e')->execute();

        $create = $this->entry($object, AuditAction::Create, [], ['id' => $article->getId(), 'title' => 'First', 'category' => 'news', 'tags' => []]);
        $collection = $this->entry($object, AuditAction::Update, ['tags' => []], ['tags' => ['x']]);

        self::assertSame(['id' => $article->getId(), 'title' => 'First', 'category' => 'news', 'tags' => ['x']], $this->history->stateAt($collection));

        $restored = $this->history->objectAt($collection);
        self::assertInstanceOf(Article::class, $restored);
        self::assertSame('First', $restored->getTitle());
        self::assertNull($restored->getCategory());
        self::assertCount(0, $restored->getTags());
        self::assertSame(['First'], [$this->history->objectAt($create)?->getTitle()]);
    }

    public function testADeletedEntityCanStillBeRestored(): void
    {
        $article = new Article('Gone');
        $this->em->persist($article);
        $this->em->flush();
        $id = $article->getId();
        $this->em->remove($article);
        $this->em->flush();
        $this->em->clear();

        [$delete, $create] = $this->history->entries(Article::class, [(string) $id]);
        self::assertSame(AuditAction::Delete->value, $delete->getAction());

        $restored = $this->history->objectAt($create);
        self::assertInstanceOf(Article::class, $restored);
        self::assertSame('Gone', $restored->getTitle());
        self::assertSame($id, $restored->getId());
    }

    public function testChangesAreReadable(): void
    {
        $category = new Category('news');
        $this->em->persist($category);
        $article = new Article('Draft');
        $this->em->persist($article);
        $this->em->flush();
        $article->setTitle('Published');
        $article->setCategory($category);
        $this->em->flush();

        $changes = [];
        foreach ($this->history->changes($this->latest()) as $change) {
            $changes[$change['field']] = $change;
        }

        self::assertSame(['Draft', 'Published', true], [$changes['title']['old'], $changes['title']['new'], $changes['title']['changed']]);
        self::assertSame([null, 'news'], [$changes['category']['old'], $changes['category']['new']]);
        self::assertSame([[], []], [$changes['tags']['old'], $changes['tags']['new']]);
        self::assertFalse($changes['tags']['changed']);
    }

    public function testAReferenceWithoutLabelIsLoadedOrNamedByItsIdentifier(): void
    {
        $kept = new Category('kept');
        $gone = new Category('gone');
        $this->em->persist($kept);
        $this->em->persist($gone);
        $this->em->flush();
        $entry = $this->entry(Article::class.': 1', AuditAction::Update, ['category' => ['id' => $gone->getId()]], ['category' => ['id' => $kept->getId()]]);
        $goneId = $gone->getId();
        $this->em->remove($gone);
        $this->em->flush();

        $changes = $this->history->changes($entry);

        self::assertSame('Category #'.$goneId, $changes[0]['old']);
        self::assertSame('kept', $changes[0]['new']);
    }

    public function testTheAuthorIsTheUserElseTheCommandElseTheIpAddress(): void
    {
        self::assertSame('anna', $this->history->author(new AuditEntry(['user' => 'anna', 'ip' => '10.0.0.1'], 'X: 1', 'update')));
        self::assertSame('app:import', $this->history->author(new AuditEntry(['command' => 'app:import'], 'X: 1', 'update')));
        self::assertSame('10.0.0.1', $this->history->author(new AuditEntry(['user' => null, 'ip' => '10.0.0.1'], 'X: 1', 'update')));
        self::assertNull($this->history->author(new AuditEntry([], 'X: 1', 'update')));
    }

    public function testTheDiffOfTwoRevisions(): void
    {
        $article = new Article('Draft');
        $this->em->persist($article);
        $this->em->flush();
        $article->setTitle('Published');
        $this->em->flush();

        [$update, $create] = $this->history->entries(Article::class, [(string) $article->getId()]);
        $diff = $this->history->diff($create, $update);

        self::assertSame(['old' => 'Draft', 'new' => 'Published', 'same' => false], $diff['title']);
        self::assertTrue($diff['status']['same']);
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     */
    private function entry(string $object, AuditAction $action, array $old, array $new): AuditEntry
    {
        $entry = new AuditEntry(['user' => 'tester'], $object, $action, [], $old, $new);
        $this->em->persist($entry);
        $this->em->flush();

        return $entry;
    }

    private function latest(): AuditEntry
    {
        // DQL: the repository is a service repository and needs the container
        $entry = $this->em->createQuery('SELECT e FROM '.AuditEntry::class.' e ORDER BY e.id DESC')->setMaxResults(1)->getOneOrNullResult();
        self::assertInstanceOf(AuditEntry::class, $entry);

        return $entry;
    }
}
