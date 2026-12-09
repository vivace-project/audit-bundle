<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Vivace\AdminBundle\Admin\AdminInterface;
use Vivace\AdminBundle\Admin\Pool;
use Vivace\AdminBundle\Model\AuditManagerInterface;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Model\AuditSubjectInterface;
use Vivace\AuditBundle\Subject\RequestAuditSubjectProvider;
use Vivace\AuditBundle\Tests\App\AdminKernel;
use Vivace\AuditBundle\Tests\Fixtures\Article;
use Vivace\AuditBundle\Tests\Fixtures\Category;
use Vivace\AuditBundle\Tests\Fixtures\Comment;
use Vivace\AuditBundle\VivaceAuditBundle;

/**
 * The bundle in the Vivace admin: the history of the audited records and the audit log.
 */
final class AdminTest extends WebTestCase
{
    private KernelBrowser $client;

    private EntityManagerInterface $em;

    protected static function getKernelClass(): string
    {
        return AdminKernel::class;
    }

    protected function setUp(): void
    {
        $this->client = self::createClient([], ['PHP_AUTH_USER' => 'alice', 'PHP_AUTH_PW' => 'alice']);

        $em = self::getContainer()->get('test.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;

        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
    }

    public function testOnlyTheAdminsOfAuditedEntitiesHaveAHistory(): void
    {
        $manager = self::getContainer()->get('vivace.admin.audit.manager');
        self::assertInstanceOf(AuditManagerInterface::class, $manager);

        self::assertTrue($manager->hasReader(Article::class));
        self::assertFalse($manager->hasReader(Category::class), 'not audited');
        self::assertFalse($manager->hasReader(Comment::class), 'audited, but "audit: false"');
        self::assertFalse($manager->hasReader(AuditEntry::class));
    }

    public function testTheHistoryShowsEveryRevisionWithItsAuthor(): void
    {
        $article = $this->article();
        $admin = $this->admin('app.admin.article');

        $crawler = $this->client->request('GET', $admin->generateUrl('history', ['id' => $article->getId()]));

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('#revisions tbody tr'));
        self::assertStringContainsString('anna', $crawler->filter('#revisions tbody')->text());
    }

    public function testARevisionShowsTheRecordAsItWasThen(): void
    {
        $article = $this->article();
        $admin = $this->admin('app.admin.article');
        [, $create] = $this->revisions($article);

        $crawler = $this->client->request('GET', $admin->generateUrl('history_view_revision', ['id' => $article->getId(), 'revision' => $create]));

        self::assertResponseIsSuccessful();
        self::assertSame('<b>Draft</b>', $crawler->filterXPath('//th[normalize-space()="Title"]/following-sibling::td[1]')->text());
        self::assertSame('Draft', $crawler->filterXPath('//th[normalize-space()="Status"]/following-sibling::td[1]')->text());
    }

    public function testTwoRevisionsCanBeCompared(): void
    {
        $article = $this->article();
        $admin = $this->admin('app.admin.article');
        [$update, $create] = $this->revisions($article);

        $crawler = $this->client->request('GET', $admin->generateUrl('history_compare_revisions', ['id' => $article->getId(), 'baseRevision' => $create, 'compareRevision' => $update]));

        self::assertResponseIsSuccessful();
        $title = $crawler->filterXPath('//th[normalize-space()="Title"]/following-sibling::td');
        self::assertSame(['<b>Draft</b>', 'Published'], $title->each(static fn ($cell): string => $cell->text()));
    }

    public function testARevisionOfAnotherRecordIsNotFound(): void
    {
        $article = $this->article();
        $other = $this->article();
        [, $create] = $this->revisions($other);

        $this->client->request('GET', $this->admin('app.admin.article')->generateUrl('history_view_revision', ['id' => $article->getId(), 'revision' => $create]));

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Every value comes from the audited data, so it is escaped: the title holds markup.
     */
    public function testTheAuditLogListsAndShowsTheEntriesEscaped(): void
    {
        $article = $this->article();
        $admin = $this->admin(VivaceAuditBundle::ADMIN);

        $crawler = $this->client->request('GET', $admin->generateUrl('list'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('anna', $crawler->filter('.vivace-ba-list, table')->first()->text());

        [$update] = $this->revisions($article);
        $this->client->request('GET', $admin->generateUrl('show', ['id' => $update]));
        self::assertResponseIsSuccessful();

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('&lt;b&gt;Draft&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>Draft</b>', $html);
        self::assertStringNotContainsString('style=', $this->client->getCrawler()->filter('.vivace-ba-content, .content')->html());
    }

    /**
     * A long value must not squeeze the names next to it, nor a long name push the values aside: the names of every
     * table of an entry (its subject and its data) take a quarter of the width.
     */
    public function testTheTablesOfAnEntryGiveTheNamesAQuarterOfTheWidth(): void
    {
        [$update] = $this->revisions($this->article());
        $crawler = $this->client->request('GET', $this->admin(VivaceAuditBundle::ADMIN)->generateUrl('show', ['id' => $update]));
        self::assertResponseIsSuccessful();

        $tables = $crawler->filter('table table');
        self::assertCount(2, $tables, 'the subject and the data; the entry has no context');
        foreach ($tables as $table) {
            self::assertSame(['w-25'], (new Crawler($table))->filter('colgroup > col:first-child')->each(static fn (Crawler $col): ?string => $col->attr('class')));
        }
    }

    /**
     * An empty column of the state before (a create) or after (a delete) would say nothing and take room: the data of
     * an entry has a column only for the states it has.
     */
    public function testTheDataOfAnEntryHasAColumnOnlyForTheStatesItHas(): void
    {
        $article = $this->article();
        [$update, $create] = $this->revisions($article);
        $this->em->remove($article);
        $this->em->flush();
        $delete = (int) $this->em->createQuery('SELECT MAX(e.id) FROM '.AuditEntry::class.' e')->getSingleScalarResult();

        $admin = $this->admin(VivaceAuditBundle::ADMIN);
        foreach ([[$create, ['Field', 'After']], [$update, ['Field', 'Before', 'After']], [$delete, ['Field', 'Before']]] as [$entry, $columns]) {
            $crawler = $this->client->request('GET', $admin->generateUrl('show', ['id' => $entry]));
            self::assertResponseIsSuccessful();

            $data = $crawler->filter('table table')->last();
            self::assertSame($columns, $data->filter('thead th')->each(static fn (Crawler $header): string => trim($header->text())));
            self::assertCount(\count($columns), $data->filter('colgroup > col'));
            self::assertCount(\count($columns), $data->filter('tbody > tr')->first()->filter('th, td'));
        }
    }

    /**
     * Newest first, also within the same second (the id, not the time), and an empty subject shows as nothing.
     */
    public function testTheAuditLogListsTheNewestEntryFirst(): void
    {
        $article = new Article('Short-lived');
        $this->em->persist($article);
        $this->em->flush();
        $this->em->remove($article);
        $this->em->flush();

        $crawler = $this->client->request('GET', $this->admin(VivaceAuditBundle::ADMIN)->generateUrl('list'));

        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('table tbody tr');
        self::assertStringContainsString('delete', $rows->eq(0)->text());
        self::assertStringContainsString('create', $rows->eq(1)->text());
        self::assertStringNotContainsString('null', $rows->eq(0)->text());
    }

    public function testTheAuditLogFiltersByTheAuthor(): void
    {
        $this->article();
        $admin = $this->admin(VivaceAuditBundle::ADMIN);

        $crawler = $this->client->request('GET', $admin->generateUrl('list', ['filter' => ['subject' => ['value' => 'anna']]]));
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('table tbody tr'));

        $crawler = $this->client->request('GET', $admin->generateUrl('list', ['filter' => ['subject' => ['value' => 'nobody']]]));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('table tbody tr'));
    }

    public function testTheAuditLogCanBeTurnedOff(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel(['environment' => 'nolog']);

        self::assertFalse(self::getContainer()->has(VivaceAuditBundle::ADMIN));
        $manager = self::getContainer()->get('vivace.admin.audit.manager');
        self::assertInstanceOf(AuditManagerInterface::class, $manager);
        self::assertTrue($manager->hasReader(Article::class), 'the history stays');
    }

    /**
     * An article recorded by "anna": created as "<b>Draft</b>", then renamed to "Published".
     */
    private function article(): Article
    {
        $subjects = self::getContainer()->get(RequestAuditSubjectProvider::class);
        self::assertInstanceOf(RequestAuditSubjectProvider::class, $subjects);
        $subjects->setSubject(new class implements AuditSubjectInterface {
            public function toArray(): array
            {
                return ['user' => 'anna'];
            }
        });

        $article = new Article('<b>Draft</b>');
        $this->em->persist($article);
        $this->em->flush();
        $article->setTitle('Published');
        $this->em->flush();

        $subjects->reset();

        return $article;
    }

    /**
     * @return list<int> the ids of the entries of an article, newest first
     */
    private function revisions(Article $article): array
    {
        $ids = $this->em->createQuery('SELECT e.id FROM '.AuditEntry::class.' e WHERE e.object = :object ORDER BY e.id DESC')
            ->setParameter('object', Article::class.': '.$article->getId())
            ->getSingleColumnResult();

        return array_map(static fn (mixed $id): int => (int) $id, $ids);
    }

    /**
     * @return AdminInterface<object>
     */
    private function admin(string $code): AdminInterface
    {
        $pool = self::getContainer()->get('vivace.admin.pool');
        self::assertInstanceOf(Pool::class, $pool);

        return $pool->getAdminByAdminCode($code);
    }
}
