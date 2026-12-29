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
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Vivace\AuditBundle\Command\ArchiveCommand;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Entity\AuditEntryFile;
use Vivace\AuditBundle\EventListener\AuditContextHeaderListener;
use Vivace\AuditBundle\EventListener\AuditDoctrineListener;
use Vivace\AuditBundle\Model\AuditAction;
use Vivace\AuditBundle\Model\AuditSubjectInterface;
use Vivace\AuditBundle\Service\AuditService;
use Vivace\AuditBundle\Subject\AuditSubjectProviderInterface;
use Vivace\AuditBundle\Tests\Fixtures\Article;
use Vivace\AuditBundle\Tests\Fixtures\Category;
use Vivace\AuditBundle\Tests\Fixtures\Comment;
use Vivace\AuditBundle\Tests\Fixtures\Invoice;
use Vivace\AuditBundle\Tests\Fixtures\Setting;
use Vivace\AuditBundle\Tests\Fixtures\SpecialTag;
use Vivace\AuditBundle\Tests\Fixtures\Tag;
use Vivace\AuditBundle\Tests\Fixtures\Translation;
use Vivace\AuditBundle\Tests\Support\QueryCounter;
use Vivace\AuditBundle\Tests\Support\TestEntityManager;

/**
 * End-to-end test spanning the listener, service and entity. It intentionally carries no coverage annotation: as an
 * integration test it exercises several units, and restricting coverage would flag every incidentally-executed class
 * as risky under beStrictAboutCoversAnnotation. Without the annotation it still contributes to coverage.
 */
class AuditIntegrationTest extends TestCase
{
    private EntityManagerInterface $em;

    private QueryCounter $queries;

    protected function setUp(): void
    {
        $this->em = $this->bootEntityManager();
    }

    private function bootEntityManager(?RequestStack $requestStack = null): EntityManagerInterface
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([
            __DIR__.'/../src/Entity',
            __DIR__.'/Fixtures',
        ], true);

        // ORM 3 on PHP 8.4: use native lazy objects for proxies so the self-contained EM boots without a specific
        // symfony/var-exporter version. Method does not exist on ORM 2 → guarded, no-op there.
        if (method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }

        $this->queries = new QueryCounter();
        $config->setMiddlewares([new LoggingMiddleware($this->queries)]);

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);

        $em = new EntityManager($connection, $config);

        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        (new AuditDoctrineListener(new AuditService($em), $this->testSubjectProvider(), $requestStack))->register($em);

        return $em;
    }

    public function testInsertIsAudited(): void
    {
        $article = new Article('Hello');
        $this->em->persist($article);
        $this->em->flush();

        $entry = $this->lastEntry();

        self::assertSame('create', $entry->getAction());
        self::assertSame(Article::class.': '.$article->getId(), $entry->getObject());
        self::assertSame('Hello', $entry->getDataNew()['title']);
    }

    public function testScalarUpdateRecordsOldAndNew(): void
    {
        $article = $this->persistArticle('Draft');

        $article->setTitle('Published');
        $this->em->flush();

        $entry = $this->lastEntry();

        self::assertSame('update', $entry->getAction());
        self::assertSame('Draft', $entry->getDataOld()['title']);
        self::assertSame('Published', $entry->getDataNew()['title']);
    }

    /**
     * Regression test for the reported bug: modifying only a ManyToMany relation used to leave no audit trail,
     * because collection changes are not part of the entity change set.
     */
    public function testManyToManyRelationChangeIsAudited(): void
    {
        $article = $this->persistArticle('With tags');
        $tag = new Tag('symfony');
        $this->em->persist($tag);
        $this->em->flush();
        $this->clearAuditEntries();

        // Only touch the relation, no scalar field changes at all.
        $article->addTag($tag);
        $this->em->flush();

        $entries = $this->auditEntries();

        self::assertCount(1, $entries, 'A pure relation change must produce exactly one audit entry');
        self::assertSame('update', $entries[0]->getAction());
        self::assertSame([$tag->getName()], $this->labels($entries[0]->getDataNew()['tags']));
        self::assertSame([], $this->labels($entries[0]->getDataOld()['tags']));
    }

    public function testCollectionChangeRecordsFullBeforeAndAfter(): void
    {
        $article = $this->persistArticle('With tags');
        foreach (['a', 'b'] as $name) {
            $tag = new Tag($name);
            $article->addTag($tag);
            $this->em->persist($tag);
        }
        $this->em->flush();
        $this->clearAuditEntries();

        // Two elements already present; add two more.
        foreach (['c', 'd'] as $name) {
            $tag = new Tag($name);
            $article->addTag($tag);
            $this->em->persist($tag);
        }
        $this->em->flush();

        $entry = $this->lastEntry();

        // Not a delta: 'old' keeps the previously present elements, 'new' is the full current collection.
        self::assertEqualsCanonicalizing(['a', 'b'], $this->labels($entry->getDataOld()['tags']));
        self::assertEqualsCanonicalizing(['a', 'b', 'c', 'd'], $this->labels($entry->getDataNew()['tags']));
    }

    public function testManyToManyRelationRemovalIsAudited(): void
    {
        $article = $this->persistArticle('With tags');
        $tag = new Tag('symfony');
        $article->addTag($tag);
        $this->em->persist($tag);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->removeTag($tag);
        $this->em->flush();

        $entries = $this->auditEntries();

        self::assertCount(1, $entries);
        self::assertSame([$tag->getName()], $this->labels($entries[0]->getDataOld()['tags']));
        self::assertSame([], $this->labels($entries[0]->getDataNew()['tags']));
    }

    /**
     * clear() schedules the collection for both deletion and update and resets the snapshot Doctrine keeps of it, so
     * it must still yield exactly one audit entry, not two, whose state before holds the removed elements: the database
     * still has them in onFlush.
     */
    public function testCollectionClearAndReaddProducesASingleEntry(): void
    {
        $article = $this->persistArticle('With tags');
        $keep = new Tag('keep');
        $drop = new Tag('drop');
        $article->addTag($drop);
        $this->em->persist($keep);
        $this->em->persist($drop);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->getTags()->clear();
        $article->addTag($keep);
        $this->em->flush();

        $entries = $this->auditEntries();

        self::assertCount(1, $entries, 'clear() + re-add must not double-log');
        self::assertSame([$drop->getName()], $this->labels($entries[0]->getDataOld()['tags']));
        self::assertSame([$keep->getName()], $this->labels($entries[0]->getDataNew()['tags']));
    }

    /**
     * Replacing the managed collection (setX(new ArrayCollection(...))) changes the association reference, so it
     * surfaces in the owner's entity change set carrying the *previous* collection. That single entity entry must show
     * the correct old→new, and the collection channel must not add a second, snapshot-less entry.
     */
    public function testReplacingTheWholeCollectionRecordsCorrectOldAndNewInOneEntry(): void
    {
        $article = new Article('x');
        $a = new Tag('a');
        $b = new Tag('b');
        $c = new Tag('c');
        $article->addTag($a);
        $article->addTag($b);
        $this->em->persist($a);
        $this->em->persist($b);
        $this->em->persist($c);
        $this->em->persist($article);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->setTags(new ArrayCollection([$a, $b, $c]));
        $this->em->flush();

        $entries = $this->auditEntries();

        self::assertCount(1, $entries, 'A collection replacement must produce exactly one entry');
        self::assertSame('update', $entries[0]->getAction());
        self::assertEqualsCanonicalizing(['a', 'b'], $this->labels($entries[0]->getDataOld()['tags']));
        self::assertEqualsCanonicalizing(['a', 'b', 'c'], $this->labels($entries[0]->getDataNew()['tags']));
    }

    public function testChangeToOnlyIgnoredFieldProducesNoEntry(): void
    {
        // Article::$lastSeen is #[AuditIgnore].
        $article = $this->persistArticle('Draft');

        $article->setLastSeen(new \DateTime('2026-07-09 10:00:00'));
        $this->em->flush();

        self::assertSame([], $this->auditEntries(), 'A housekeeping-only change must not be audited');
    }

    public function testIgnoredFieldIsStillLoggedWhenARealChangeIsAudited(): void
    {
        $article = $this->persistArticle('Draft'); // lastSeen is null at this point

        $article->setTitle('Published');
        $article->setLastSeen(new \DateTime('2026-07-09 10:00:00'));
        $this->em->flush();

        $entry = $this->lastEntry();

        // lastSeen alone would not trigger, but since the title changed the entry exists, and then the ignored
        // field's value is logged with accurate old/new for context.
        self::assertSame('Published', $entry->getDataNew()['title']);
        self::assertArrayHasKey('lastSeen', $entry->getDataNew());
        self::assertNull($entry->getDataOld()['lastSeen']);
        self::assertNotNull($entry->getDataNew()['lastSeen']);
    }

    public function testMaskedFieldValueIsRedactedInBothOldAndNew(): void
    {
        // Article::$secret is #[AuditMask].
        $article = new Article('Draft');
        $article->setSecret('super-secret-old');
        $this->em->persist($article);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->setSecret('super-secret-new');
        $this->em->flush();

        $entry = $this->lastEntry();
        $encoded = json_encode([$entry->getDataOld(), $entry->getDataNew()]);

        self::assertSame(AuditService::MASK, $entry->getDataOld()['secret']);
        self::assertSame(AuditService::MASK, $entry->getDataNew()['secret']);
        self::assertStringNotContainsString('super-secret', (string) $encoded, 'The real value must never reach the log');
    }

    public function testDeletionIsAudited(): void
    {
        $article = $this->persistArticle('Doomed');
        $id = $article->getId();

        $this->em->remove($article);
        $this->em->flush();

        $entry = $this->lastEntry();

        self::assertSame('delete', $entry->getAction());
        self::assertSame(Article::class.': '.$id, $entry->getObject());
        self::assertSame('Doomed', $entry->getDataOld()['title']);
    }

    // --- ManyToMany: full matrix ------------------------------------------------------------------------------

    public function testPartialRemovalRecordsFullBeforeAndAfter(): void
    {
        $article = $this->persistArticle('a');
        [$a, $b, $c] = $this->persistTags('a', 'b', 'c');
        $article->addTag($a);
        $article->addTag($b);
        $article->addTag($c);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->removeTag($b);
        $this->em->flush();

        $entry = $this->lastEntry();
        self::assertCount(1, $this->auditEntries());
        self::assertEqualsCanonicalizing(['a', 'b', 'c'], $this->labels($entry->getDataOld()['tags']));
        self::assertEqualsCanonicalizing(['a', 'c'], $this->labels($entry->getDataNew()['tags']));
    }

    public function testMixedAddAndRemoveInOneFlush(): void
    {
        $article = $this->persistArticle('a');
        [$a, $b, $c] = $this->persistTags('a', 'b', 'c');
        $article->addTag($a);
        $article->addTag($b);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->removeTag($a);
        $article->addTag($c);
        $this->em->flush();

        $entry = $this->lastEntry();
        self::assertCount(1, $this->auditEntries());
        self::assertEqualsCanonicalizing(['a', 'b'], $this->labels($entry->getDataOld()['tags']));
        self::assertEqualsCanonicalizing(['b', 'c'], $this->labels($entry->getDataNew()['tags']));
    }

    /**
     * clear() resets the snapshot Doctrine keeps of the collection and leaves empty diffs; the elements it had come
     * from the database.
     */
    public function testPureClearIsRecordedWithTheElementsItHad(): void
    {
        $article = $this->persistArticle('a');
        [$a, $b] = $this->persistTags('a', 'b');
        $article->addTag($a);
        $article->addTag($b);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->getTags()->clear();
        $this->em->flush();

        $entries = $this->auditEntries();
        self::assertCount(1, $entries);
        self::assertSame('update', $entries[0]->getAction());
        self::assertEqualsCanonicalizing(['a', 'b'], $this->labels($entries[0]->getDataOld()['tags']));
        self::assertSame([], $entries[0]->getDataNew()['tags']);
    }

    public function testClearingAndRefillingWithTheSameElementsRecordsNothing(): void
    {
        $article = $this->persistArticle('a');
        [$a] = $this->persistTags('a');
        $article->addTag($a);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->getTags()->clear();
        $article->addTag($a);
        $this->em->flush();

        self::assertCount(0, $this->auditEntries());
    }

    /**
     * An element added to a collection that is not loaded, inserted by the same flush: its entry is completed after the
     * flush, when the database holds the element as well; it must appear once.
     */
    public function testANewElementOfACollectionThatIsNotLoadedAppearsOnce(): void
    {
        $article = $this->persistArticle('a');
        [$a] = $this->persistTags('a');
        $article->addTag($a);
        $this->em->flush();
        $this->clearAuditEntries();
        $this->em->clear();

        $article = $this->em->find(Article::class, $article->getId());
        self::assertInstanceOf(Article::class, $article);
        $b = new Tag('b');
        $this->em->persist($b);
        // add() rather than addTag(), whose contains() would load the collection
        $article->getTags()->add($b);
        $this->em->flush();

        // "a" is not loaded, so its reference holds its identifier only
        $tags = $this->lastEntry()->getDataNew()['tags'];
        self::assertIsArray($tags);
        self::assertSame([$a->getId(), $b->getId()], array_column($tags, 'id'));
    }

    public function testReplacingWithIdenticalElementsProducesNoEntry(): void
    {
        $article = $this->persistArticle('a');
        [$a, $b] = $this->persistTags('a', 'b');
        $article->addTag($a);
        $article->addTag($b);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->setTags(new ArrayCollection([$a, $b]));
        $this->em->flush();

        self::assertCount(0, $this->auditEntries(), 'Replacing with the same elements is not a change');
    }

    public function testCreateWithCollectionIsASingleCreateEntry(): void
    {
        [$a, $b] = $this->persistTags('a', 'b');
        $this->em->flush();
        $this->clearAuditEntries();

        $article = new Article('new');
        $article->addTag($a);
        $article->addTag($b);
        $this->em->persist($article);
        $this->em->flush();

        $entries = $this->auditEntries();
        self::assertCount(1, $entries, 'A create with a collection must not add a separate collection entry');
        self::assertSame('create', $entries[0]->getAction());
        self::assertEqualsCanonicalizing(['a', 'b'], $this->labels($entries[0]->getDataNew()['tags']));
    }

    /**
     * One save is one entry: the history shows it as one revision.
     */
    public function testScalarAndCollectionChangeInSameFlushAreOneEntry(): void
    {
        $article = $this->persistArticle('Draft');
        [$a] = $this->persistTags('a');
        $this->em->flush();
        $this->clearAuditEntries();

        $article->setTitle('Published');
        $article->addTag($a);
        $this->em->flush();

        $entries = $this->auditEntries();
        self::assertCount(1, $entries, 'Scalar change and collection change are one entry');
        self::assertSame(['Draft', 'Published'], [$entries[0]->getDataOld()['title'], $entries[0]->getDataNew()['title']]);
        self::assertSame([[], ['a']], [$this->labels($entries[0]->getDataOld()['tags']), $this->labels($entries[0]->getDataNew()['tags'])]);
    }

    public function testReplaceAndScalarChangeInOneFlushIsOneEntry(): void
    {
        $article = $this->persistArticle('Draft');
        [$a, $b] = $this->persistTags('a', 'b');
        $article->addTag($a);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->setTitle('Published');
        $article->setTags(new ArrayCollection([$a, $b]));
        $this->em->flush();

        $entries = $this->auditEntries();
        self::assertCount(1, $entries, 'A replacement rides the same entity entry as the scalar change');

        $entry = $entries[0];
        self::assertSame('Draft', $entry->getDataOld()['title']);
        self::assertSame('Published', $entry->getDataNew()['title']);
        self::assertEqualsCanonicalizing(['a'], $this->labels($entry->getDataOld()['tags']));
        self::assertEqualsCanonicalizing(['a', 'b'], $this->labels($entry->getDataNew()['tags']));
    }

    // --- ManyToOne (to-one) -----------------------------------------------------------------------------------

    public function testToOneAssociationSetFromNull(): void
    {
        $article = $this->persistArticle('a');
        $cat = new Category('news');
        $this->em->persist($cat);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->setCategory($cat);
        $this->em->flush();

        $entry = $this->lastEntry();
        self::assertNull($entry->getDataOld()['category']);
        self::assertSame('news', $this->label($entry->getDataNew()['category']));
    }

    public function testToOneAssociationChanged(): void
    {
        $article = $this->persistArticle('a');
        $c1 = new Category('news');
        $c2 = new Category('sports');
        $article->setCategory($c1);
        $this->em->persist($c1);
        $this->em->persist($c2);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->setCategory($c2);
        $this->em->flush();

        $entry = $this->lastEntry();
        self::assertSame('news', $this->label($entry->getDataOld()['category']));
        self::assertSame('sports', $this->label($entry->getDataNew()['category']));
    }

    public function testToOneAssociationCleared(): void
    {
        $article = $this->persistArticle('a');
        $cat = new Category('news');
        $article->setCategory($cat);
        $this->em->persist($cat);
        $this->em->flush();
        $this->clearAuditEntries();

        $article->setCategory(null);
        $this->em->flush();

        $entry = $this->lastEntry();
        self::assertSame('news', $this->label($entry->getDataOld()['category']));
        self::assertNull($entry->getDataNew()['category']);
    }

    // --- OneToMany (inverse) ----------------------------------------------------------------------------------

    public function testOneToManyChangeAuditsBothTheInverseCollectionAndTheOwningChild(): void
    {
        $article = $this->persistArticle('a');

        $comment = new Comment('nice');
        $article->addComment($comment); // touches the inverse Article::$comments AND the owning Comment::$article
        $this->em->persist($comment);
        $this->em->flush();

        $entries = $this->auditEntries();
        self::assertCount(2, $entries);

        $byAction = [];
        foreach ($entries as $entry) {
            $byAction[$entry->getAction()] = $entry;
        }

        // The owning child (ManyToOne) is audited on insert.
        self::assertArrayHasKey('create', $byAction);
        self::assertStringStartsWith(Comment::class, $byAction['create']->getObject());
        self::assertSame('a', $this->label($byAction['create']->getDataNew()['article']));

        // The inverse collection change is audited on the parent.
        self::assertArrayHasKey('update', $byAction);
        self::assertStringStartsWith(Article::class, $byAction['update']->getObject());
        self::assertEqualsCanonicalizing([], $this->labels($byAction['update']->getDataOld()['comments']));
        self::assertEqualsCanonicalizing(['nice'], $this->labels($byAction['update']->getDataNew()['comments']));
    }

    // --- other change types -----------------------------------------------------------------------------------

    /**
     * A classic Doctrine proxy (PHP 8.2 and 8.3, or an ORM without native lazy objects) is a subclass in the namespace
     * Proxies\__CG__; the entry must still name the entity's own class, or findByObject() would not find it.
     */
    public function testAnUpdateThroughAProxyNamesTheEntityClass(): void
    {
        $article = $this->persistArticle('Draft');
        $id = $article->getId();
        $this->em->clear();

        $proxy = $this->em->getReference(Article::class, $id);
        self::assertNotNull($proxy);
        $proxy->setTitle('Published');
        $this->em->flush();

        self::assertSame(Article::class.': '.$id, $this->lastEntry()->getObject());
    }

    /**
     * SQLite returns a decimal without its trailing zeros, so Doctrine sees "10.5" set to "10.50" as a change. By default
     * the entry records what Doctrine reports.
     */
    public function testADecimalThatOnlyChangesItsNotationIsAChangeByDefault(): void
    {
        $id = $this->persistInvoice('10.50');

        $invoice = $this->em->find(Invoice::class, $id);
        self::assertInstanceOf(Invoice::class, $invoice);
        $invoice->setAmount('10.50');
        $this->em->flush();

        self::assertSame(['10.5', '10.50'], [$this->lastEntry()->getDataOld()['amount'], $this->lastEntry()->getDataNew()['amount']]);
    }

    /**
     * With ignore_decimal_notation, only the notation changed: no entry, and no change in an entry about something else.
     */
    public function testADecimalThatOnlyChangesItsNotationCanBeNoChange(): void
    {
        $this->em = TestEntityManager::create(ignoreDecimalNotation: true);
        $id = $this->persistInvoice('10.50');

        $invoice = $this->em->find(Invoice::class, $id);
        self::assertInstanceOf(Invoice::class, $invoice);
        $invoice->setAmount('10.50');
        $this->em->flush();

        self::assertCount(0, $this->auditEntries());

        $invoice->setAmount('10.50');
        $invoice->setNote('Paid in cash');
        $this->em->flush();

        $entry = $this->lastEntry();
        self::assertSame($entry->getDataOld()['amount'], $entry->getDataNew()['amount']);
        self::assertSame([null, 'Paid in cash'], [$entry->getDataOld()['note'], $entry->getDataNew()['note']]);

        $invoice->setAmount('11.00');
        $this->em->flush();

        self::assertSame('11.00', $this->lastEntry()->getDataNew()['amount']);
        self::assertCount(2, $this->auditEntries());
    }

    /**
     * An invoice stored and loaded again, so its amount is what SQLite returns; without entries.
     */
    private function persistInvoice(string $amount): int
    {
        $invoice = new Invoice($amount);
        $this->em->persist($invoice);
        $this->em->flush();
        $id = $invoice->getId();
        self::assertNotNull($id);
        $this->em->clear();
        $this->clearAuditEntries();

        return $id;
    }

    // --- references -------------------------------------------------------------------------------------------

    public function testRelationsAreRecordedAsReferences(): void
    {
        $article = $this->persistArticle('a');
        $category = new Category('news');
        [$tag] = $this->persistTags('x');
        $this->em->persist($category);
        $article->setCategory($category);
        $article->addTag($tag);
        $this->em->flush();

        $new = $this->lastEntry()->getDataNew();
        self::assertSame(['id' => $category->getId(), 'label' => 'news'], $new['category']);
        self::assertSame([['id' => $tag->getId(), 'label' => 'x']], $new['tags']);
    }

    public function testAReferenceNamesTheClassOnlyWhenItDiffersFromTheMapping(): void
    {
        $article = $this->persistArticle('a');
        [$tag] = $this->persistTags('plain');
        $special = new SpecialTag('special');
        $this->em->persist($special);
        $article->addTag($tag);
        $article->addTag($special);
        $this->em->flush();

        self::assertSame([
            ['id' => $tag->getId(), 'label' => 'plain'],
            ['id' => $special->getId(), 'class' => SpecialTag::class, 'label' => 'special'],
        ], $this->lastEntry()->getDataNew()['tags']);
    }

    /**
     * Relations that are not loaded stay so: the entry has their identifiers, read without loading anything, and the
     * stored elements of the collections of all changed entities come from one query per collection field.
     */
    public function testUnloadedRelationsAreReadWithoutLoadingThem(): void
    {
        $ids = [];
        foreach (['one', 'two', 'three'] as $title) {
            $article = new Article($title);
            $category = new Category('cat-'.$title);
            [$tag] = $this->persistTags('tag-'.$title);
            $comment = new Comment('comment-'.$title);
            $article->setCategory($category);
            $article->addTag($tag);
            $article->addComment($comment);
            $this->em->persist($category);
            $this->em->persist($comment);
            $this->em->persist($article);
            $this->em->flush();
            $ids[$title] = ['article' => $article->getId(), 'category' => $category->getId(), 'tag' => $tag->getId(), 'comment' => $comment->getId()];
        }
        $this->em->clear();
        $this->clearAuditEntries();

        $articles = $this->em->createQuery('SELECT a FROM '.Article::class.' a ORDER BY a.id')->getResult();
        foreach ($articles as $article) {
            $article->setTitle($article->getTitle().'!');
        }

        $before = \count($this->queries->statements);
        $this->em->flush();

        // the stored tags and comments of all three articles: one query per collection field
        self::assertCount(2, $this->queries->selectsSince($before));

        $unitOfWork = $this->em->getUnitOfWork();
        foreach ($articles as $article) {
            self::assertTrue($unitOfWork->isUninitializedObject($article->getCategory()), 'the category stays unloaded');
            self::assertFalse($article->getTags()->isInitialized(), 'the tags stay unloaded');
        }

        $entries = $this->auditEntries();
        self::assertCount(3, $entries);
        foreach ($entries as $i => $entry) {
            $expected = array_values($ids)[$i];
            self::assertSame(['id' => $expected['category']], $entry->getDataNew()['category'], 'an unloaded relation has no label');
            self::assertSame([['id' => $expected['tag']]], $entry->getDataNew()['tags']);
            self::assertSame([['id' => $expected['comment']]], $entry->getDataNew()['comments']);
            self::assertSame($entry->getDataNew()['tags'], $entry->getDataOld()['tags']);
        }
    }

    public function testAReferenceToAnEntityInsertedInTheSameFlushGetsItsIdentifier(): void
    {
        $article = $this->persistArticle('a');
        $tag = new Tag('new');
        $this->em->persist($tag);
        $article->addTag($tag);
        $this->em->flush();

        $expected = [['id' => $tag->getId(), 'label' => 'new']];
        self::assertSame($expected, $this->lastEntry()->getDataNew()['tags']);

        $this->em->clear();
        self::assertSame($expected, $this->lastEntry()->getDataNew()['tags'], 'the stored entry has the identifier too');
    }

    public function testACreateHasTheIdentifiersOfTheRelationsInsertedWithIt(): void
    {
        $article = new Article('a');
        $category = new Category('news');
        $comment = new Comment('first');
        $article->setCategory($category);
        $article->addComment($comment);
        $this->em->persist($category);
        $this->em->persist($comment);
        $this->em->persist($article);
        $this->em->flush();

        $create = null;
        foreach ($this->auditEntries() as $entry) {
            if (Article::class.': '.$article->getId() === $entry->getObject()) {
                $create = $entry;
            }
        }
        self::assertNotNull($create);
        self::assertSame(AuditAction::Create->value, $create->getAction());
        self::assertSame(['id' => $category->getId(), 'label' => 'news'], $create->getDataNew()['category']);
        self::assertSame([['id' => $comment->getId(), 'label' => 'first']], $create->getDataNew()['comments']);
    }

    public function testADeleteHasTheStoredElementsOfAnUnloadedCollection(): void
    {
        $article = $this->persistArticle('a');
        [$x, $y] = $this->persistTags('x', 'y');
        $article->addTag($x);
        $article->addTag($y);
        $this->em->flush();
        $id = $article->getId();
        $this->em->clear();
        $this->clearAuditEntries();

        $article = $this->em->find(Article::class, $id);
        self::assertNotNull($article);
        $this->em->remove($article);
        $this->em->flush();

        $entry = $this->lastEntry();
        self::assertSame(AuditAction::Delete->value, $entry->getAction());
        self::assertSame([['id' => $x->getId()], ['id' => $y->getId()]], $entry->getDataOld()['tags']);
    }

    /**
     * ORM 2 keeps a collection unloaded when an element is added; ORM 3 loads it. Either way, the state before has the
     * stored elements.
     */
    public function testAddingToAnUnloadedCollectionKeepsTheStoredElementsBefore(): void
    {
        $article = $this->persistArticle('a');
        [$x, $y] = $this->persistTags('x', 'y');
        $article->addTag($x);
        $this->em->flush();
        $id = $article->getId();
        $this->em->clear();
        $this->clearAuditEntries();

        $article = $this->em->find(Article::class, $id);
        $y = $this->em->find(Tag::class, $y->getId());
        self::assertNotNull($article);
        self::assertNotNull($y);
        // add() directly: Article::addTag() calls contains() first, which loads the collection
        $article->getTags()->add($y);
        $this->em->flush();

        $entry = $this->lastEntry();
        self::assertSame([$x->getId()], array_column($entry->getDataOld()['tags'], 'id'));
        self::assertEqualsCanonicalizing([$x->getId(), $y->getId()], array_column($entry->getDataNew()['tags'], 'id'));
    }

    // --- identifiers ------------------------------------------------------------------------------------------

    public function testAnEntityWithoutGetIdIsDescribedByItsIdentifier(): void
    {
        $setting = new Setting('theme', 'light');
        $this->em->persist($setting);
        $this->em->flush();
        $setting->setValue('dark');
        $this->em->flush();

        self::assertSame(Setting::class.': theme', $this->lastEntry()->getObject());
    }

    public function testAnEntityWithACompositeIdentifierIsDescribedByAllOfIt(): void
    {
        $translation = new Translation('de', 'title', 'Titel');
        $this->em->persist($translation);
        $this->em->flush();
        $translation->setText('Überschrift');
        $this->em->flush();

        self::assertSame(Translation::class.': de, title', $this->lastEntry()->getObject());
    }

    // --- entries ----------------------------------------------------------------------------------------------

    public function testAnEntryIsNeverChangedOnceWritten(): void
    {
        $entry = (new AuditService($this->em))->recordAndFlush($this->testSubjectProvider()->getSubject(), 'X: 1', 'export', [], [], ['a' => 1]);
        $this->em->getClassMetadata(AuditEntry::class)->setFieldValue($entry, 'object', 'Y: 2');
        $this->em->flush();
        $this->em->clear();

        self::assertSame('X: 1', $this->lastEntry()->getObject());
    }

    public function testAnExplicitEntryKeepsWhenItsEventHappened(): void
    {
        $happened = new \DateTimeImmutable('2026-01-02 03:04:05');
        (new AuditService($this->em))->recordIsolated($this->testSubjectProvider()->getSubject(), 'X: 1', 'import', originatedAt: $happened);
        $this->em->clear();

        self::assertEquals($happened, $this->lastEntry()->getOriginatedAt());
    }

    public function testNonAuditedEntityIsNotLogged(): void
    {
        // Category does not implement AuditInterface.
        $this->em->persist(new Category('news'));
        $this->em->flush();

        self::assertCount(0, $this->auditEntries());
    }

    public function testCreateMasksSensitiveFields(): void
    {
        $article = new Article('a');
        $article->setSecret('top-secret');
        $this->em->persist($article);
        $this->em->flush();

        $entry = $this->lastEntry();
        self::assertSame('create', $entry->getAction());
        self::assertSame(AuditService::MASK, $entry->getDataNew()['secret']);
        self::assertStringNotContainsString('top-secret', (string) json_encode($entry->getDataNew()));
    }

    public function testSubjectIsRecordedOnEntry(): void
    {
        $article = new Article('a');
        $this->em->persist($article);
        $this->em->flush();

        self::assertSame(['user' => 'tester'], $this->lastEntry()->getSubject());
    }

    public function testRequestContextIsRecordedOnEntry(): void
    {
        $request = new Request();
        $request->attributes->set(AuditContextHeaderListener::REQUEST_ATTRIBUTE, ['onBehalfOf' => 'agent-007']);
        $stack = new RequestStack();
        $stack->push($request);

        $this->em = $this->bootEntityManager($stack);

        $article = $this->persistArticle('Draft');
        $article->setTitle('Published');
        $this->em->flush();

        self::assertSame(['onBehalfOf' => 'agent-007'], $this->lastEntry()->getContext());
    }

    public function testEntityNullValueGettersDoNotViolateTypes(): void
    {
        $entry = new AuditEntry(['user' => 't'], 'X: 1', 'export');

        self::assertSame([], $entry->getContext());
        self::assertSame([], $entry->getDataOld());
        self::assertSame([], $entry->getDataNew());

        self::assertNull((new AuditEntryFile($entry, '/tmp/x', null, 'data'))->getType());
    }

    public function testRecordIsolatedWritesWithoutOrmFlush(): void
    {
        $service = new AuditService($this->em);

        $entry = $service->recordIsolated($this->testSubjectProvider()->getSubject(), 'App\\Foo: 7', 'export', ['k' => 'v']);

        // No em->flush() was called: the DBAL path wrote the row immediately and assigned the generated id.
        self::assertNotNull($entry->getId());

        $this->em->clear();
        $rows = $this->auditEntries();

        self::assertCount(1, $rows);
        self::assertSame('export', $rows[0]->getAction());
        self::assertSame('App\\Foo: 7', $rows[0]->getObject());
        self::assertSame(['k' => 'v'], $rows[0]->getContext());
        self::assertSame(['user' => 'tester'], $rows[0]->getSubject());
    }

    public function testFilesAreRemovedWithTheirEntry(): void
    {
        $entry = new AuditEntry(['user' => 't'], 'X: 1', 'create');
        $entry->addFile(new AuditEntryFile($entry, '/tmp/x', null, 'data'));

        $this->em->persist($entry); // cascade persist reaches the file
        $this->em->flush();

        $fileId = $entry->getFiles()->first()->getId();
        self::assertNotNull($fileId);

        $this->em->remove($entry);
        $this->em->flush();
        $this->em->clear();

        self::assertNull($this->em->getRepository(AuditEntryFile::class)->find($fileId), 'file should be orphan-removed with its entry');
    }

    public function testArchiveExportsThenDeletesOnlyExportedAndKeepsNewer(): void
    {
        $this->persistAuditEntryAt('Old: 1', new \DateTimeImmutable('-2 years'), ['a' => 1]);
        $this->persistAuditEntryAt('New: 1', new \DateTimeImmutable('now'), ['b' => 2]);
        $this->em->clear();

        $export = tempnam(sys_get_temp_dir(), 'audit-archive-') ?: sys_get_temp_dir().'/audit-archive.jsonl';

        $tester = new CommandTester(new ArchiveCommand($this->em));
        $tester->execute(['--before' => '1 year ago', '--output' => $export]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        $remaining = $this->auditEntries();
        self::assertCount(1, $remaining, 'only the entry newer than the cutoff should remain');
        self::assertSame('New: 1', $remaining[0]->getObject());

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($export))));
        self::assertCount(1, $lines, 'exactly the deleted entry should be in the export');
        $decoded = json_decode($lines[0], true);
        self::assertSame('Old: 1', $decoded['object']);
        self::assertSame(['a' => 1], $decoded['dataNew']);

        @unlink($export);
    }

    public function testArchiveDryRunDeletesNothing(): void
    {
        $this->persistAuditEntryAt('Old: 1', new \DateTimeImmutable('-2 years'), []);
        $this->em->clear();

        $tester = new CommandTester(new ArchiveCommand($this->em));
        $tester->execute(['--before' => '1 year ago', '--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertCount(1, $this->auditEntries(), 'dry-run must not delete anything');
        self::assertStringContainsString('dry-run', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $dataNew
     */
    private function persistAuditEntryAt(string $object, \DateTimeImmutable $createdAt, array $dataNew): void
    {
        $entry = new AuditEntry(['user' => 't'], $object, 'update', [], [], $dataNew);
        $this->em->persist($entry);
        $this->em->flush();

        // Entries record their own time and are read-only, so an older one is made in the database.
        $this->em->getConnection()->update('audit_entry', ['created_at' => $createdAt], ['id' => $entry->getId()], ['created_at' => 'datetime_immutable']);
    }

    private function persistArticle(string $title): Article
    {
        $article = new Article($title);
        $this->em->persist($article);
        $this->em->flush();
        $this->clearAuditEntries();

        return $article;
    }

    /**
     * @return list<Tag>
     */
    private function persistTags(string ...$names): array
    {
        $tags = [];

        foreach ($names as $name) {
            $tag = new Tag($name);
            $this->em->persist($tag);
            $tags[] = $tag;
        }

        return $tags;
    }

    /**
     * @return list<AuditEntry>
     */
    private function auditEntries(): array
    {
        return $this->em
            ->createQuery(\sprintf('SELECT e FROM %s e ORDER BY e.id ASC', AuditEntry::class))
            ->getResult();
    }

    private function lastEntry(): AuditEntry
    {
        $entries = $this->auditEntries();

        self::assertNotEmpty($entries, 'Expected at least one audit entry');

        return $entries[array_key_last($entries)];
    }

    /**
     * The labels of a list of references.
     *
     * @return list<string|null>
     */
    private function labels(mixed $references): array
    {
        self::assertIsArray($references);

        return array_values(array_map($this->label(...), $references));
    }

    private function label(mixed $reference): ?string
    {
        if (null === $reference) {
            return null;
        }
        self::assertIsArray($reference);
        self::assertArrayHasKey('id', $reference);

        return isset($reference['label']) && \is_string($reference['label']) ? $reference['label'] : null;
    }

    private function clearAuditEntries(): void
    {
        // Direct DQL delete: resets the audit table between assertions without detaching the fixture entities.
        $this->em->createQuery('DELETE FROM '.AuditEntry::class.' e')->execute();
    }

    private function testSubjectProvider(): AuditSubjectProviderInterface
    {
        return new class implements AuditSubjectProviderInterface {
            public function getSubject(): AuditSubjectInterface
            {
                return new class implements AuditSubjectInterface {
                    public function toArray(): array
                    {
                        return ['user' => 'tester'];
                    }
                };
            }
        };
    }
}
