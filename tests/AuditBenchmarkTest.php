<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\EventListener\AuditDoctrineListener;
use Vivace\AuditBundle\Model\AuditSubjectInterface;
use Vivace\AuditBundle\Service\AuditService;
use Vivace\AuditBundle\Subject\AuditSubjectProviderInterface;
use Vivace\AuditBundle\Tests\Fixtures\Article;
use Vivace\AuditBundle\Tests\Fixtures\Category;
use Vivace\AuditBundle\Tests\Fixtures\Comment;
use Vivace\AuditBundle\Tests\Fixtures\Tag;
use Vivace\AuditBundle\Tests\Support\QueryCounter;

/**
 * Not a correctness test: it measures the runtime cost the audit layer adds on top of plain Doctrine, so it is
 * excluded from the normal suite. Run it explicitly:
 *
 *   vendor/bin/phpunit --group benchmark
 */
#[Group('benchmark')]
class AuditBenchmarkTest extends TestCase
{
    private const ENTITIES = 4000;
    private const COLLECTION = 2000;
    private const BATCH = 500;

    public function testBenchmark(): void
    {
        $results = [
            'insert (scalar only)' => $this->compare(fn (EntityManagerInterface $em) => $this->benchInsert($em, self::ENTITIES), self::ENTITIES),
            'update (scalar only)' => $this->compare(fn (EntityManagerInterface $em) => $this->benchUpdate($em, self::ENTITIES), self::ENTITIES),
            'update (ManyToMany add)' => $this->compare(fn (EntityManagerInterface $em) => $this->benchCollection($em, self::COLLECTION), self::COLLECTION),
            'update (lazy relations)' => $this->compare(fn (EntityManagerInterface $em) => $this->benchLazyRelations($em, self::COLLECTION), self::COLLECTION),
        ];

        $this->report($results);

        // Sanity: the audit layer actually recorded one entry per changed entity in each scenario.
        foreach ($results as $label => $r) {
            self::assertSame($r['n'], $r['entries'], \sprintf('%s: expected one audit entry per change', $label));
        }
    }

    /** @var array<int, QueryCounter> query counter of each entity manager */
    private array $counters = [];

    /**
     * @param callable(EntityManagerInterface): array{float, int} $scenario returns the milliseconds and the number of
     *                                                                      queries of its timed section
     *
     * @return array{native: float, audit: float, nativeQueries: int, auditQueries: int, entries: int, n: int}
     */
    private function compare(callable $scenario, int $n): array
    {
        [$nativeMs, $nativeQueries] = $scenario($this->bootEntityManager(false));

        $audit = $this->bootEntityManager(true);
        [$auditMs, $auditQueries] = $scenario($audit);
        $entries = (int) $audit->createQuery('SELECT COUNT(e.id) FROM '.AuditEntry::class.' e')->getSingleScalarResult();

        return ['native' => $nativeMs, 'audit' => $auditMs, 'nativeQueries' => $nativeQueries, 'auditQueries' => $auditQueries, 'entries' => $entries, 'n' => $n];
    }

    /**
     * @return array{float, int}
     */
    private function benchInsert(EntityManagerInterface $em, int $n): array
    {
        return $this->time($em, static function () use ($em, $n): void {
            for ($i = 0; $i < $n; ++$i) {
                $em->persist(new Article('article-'.$i));

                if (($i + 1) % self::BATCH === 0) {
                    $em->flush();
                    $em->clear();
                }
            }

            $em->flush();
        });
    }

    /**
     * @return array{float, int}
     */
    private function benchUpdate(EntityManagerInterface $em, int $n): array
    {
        $this->seedArticles($em, $n);
        $this->truncateAudit($em);

        return $this->time($em, static function () use ($em): void {
            $i = 0;

            foreach ($em->createQuery('SELECT a FROM '.Article::class.' a ORDER BY a.id')->toIterable() as $article) {
                $article->setTitle($article->getTitle().'-x');

                if (0 === ++$i % self::BATCH) {
                    $em->flush();
                }
            }

            $em->flush();
        });
    }

    /**
     * @return array{float, int}
     */
    private function benchCollection(EntityManagerInterface $em, int $n): array
    {
        $this->seedArticles($em, $n);

        $tags = [];
        foreach (['red', 'green', 'blue'] as $name) {
            $tag = new Tag($name);
            $em->persist($tag);
            $tags[] = $tag;
        }
        $em->flush();
        $this->truncateAudit($em);

        return $this->time($em, static function () use ($em, $tags): void {
            $i = 0;

            foreach ($em->createQuery('SELECT a FROM '.Article::class.' a ORDER BY a.id')->toIterable() as $article) {
                foreach ($tags as $tag) {
                    $article->addTag($tag);
                }

                if (0 === ++$i % self::BATCH) {
                    $em->flush();
                }
            }

            $em->flush();
        });
    }

    /**
     * Only the title changes, while every article has a category, two tags and a comment that are not loaded: what the
     * audit layer reads of the relations shows in the number of queries.
     *
     * @return array{float, int}
     */
    private function benchLazyRelations(EntityManagerInterface $em, int $n): array
    {
        $tags = [];
        foreach (range(1, 10) as $i) {
            $tag = new Tag('tag-'.$i);
            $em->persist($tag);
            $tags[] = $tag;
        }
        for ($i = 0; $i < $n; ++$i) {
            $article = new Article('article-'.$i);
            $category = new Category('category-'.$i);
            $comment = new Comment('comment-'.$i);
            $article->setCategory($category);
            $article->addTag($tags[$i % 10]);
            $article->addTag($tags[($i + 1) % 10]);
            $article->addComment($comment);
            $em->persist($category);
            $em->persist($comment);
            $em->persist($article);
        }
        $em->flush();
        $em->clear();
        $this->truncateAudit($em);

        return $this->time($em, static function () use ($em): void {
            $i = 0;

            foreach ($em->createQuery('SELECT a FROM '.Article::class.' a ORDER BY a.id')->toIterable() as $article) {
                $article->setTitle($article->getTitle().'-x');

                if (0 === ++$i % self::BATCH) {
                    $em->flush();
                }
            }

            $em->flush();
        });
    }

    private function seedArticles(EntityManagerInterface $em, int $n): void
    {
        for ($i = 0; $i < $n; ++$i) {
            $em->persist(new Article('article-'.$i));

            if (($i + 1) % self::BATCH === 0) {
                $em->flush();
                $em->clear();
            }
        }

        $em->flush();
        $em->clear();
    }

    private function truncateAudit(EntityManagerInterface $em): void
    {
        $em->createQuery('DELETE FROM '.AuditEntry::class.' e')->execute();
    }

    /**
     * @return array{float, int} milliseconds and number of queries of $fn
     */
    private function time(EntityManagerInterface $em, callable $fn): array
    {
        $counter = $this->counters[spl_object_id($em)];
        $queries = $counter->count;
        $start = microtime(true);
        $fn();

        return [(microtime(true) - $start) * 1000.0, $counter->count - $queries];
    }

    /**
     * @param array<string, array{native: float, audit: float, nativeQueries: int, auditQueries: int, entries: int, n: int}> $results
     */
    private function report(array $results): void
    {
        $lines = [
            '',
            \sprintf('Audit overhead benchmark (%s, in-memory SQLite, PHP %s)', $this->ormVersion(), \PHP_VERSION),
            str_repeat('-', 110),
            \sprintf('%-26s %8s %10s %10s %10s %14s %22s', 'scenario', 'changes', 'native ms', 'audit ms', 'factor', 'µs / change', 'queries native/audit'),
            str_repeat('-', 110),
        ];

        foreach ($results as $label => $r) {
            $lines[] = \sprintf(
                '%-26s %8d %10.1f %10.1f %9.2fx %14.1f %22s',
                $label,
                $r['n'],
                $r['native'],
                $r['audit'],
                $r['native'] > 0 ? $r['audit'] / $r['native'] : 0,
                ($r['audit'] - $r['native']) / $r['n'] * 1000.0,
                $r['nativeQueries'].' / '.$r['auditQueries'],
            );
        }

        $lines[] = str_repeat('-', 110);
        $lines[] = '';

        fwrite(\STDERR, implode("\n", $lines)."\n");
    }

    private function ormVersion(): string
    {
        return 'ORM '.\Composer\InstalledVersions::getVersion('doctrine/orm');
    }

    private function bootEntityManager(bool $withAudit): EntityManagerInterface
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([
            __DIR__.'/../src/Entity',
            __DIR__.'/Fixtures',
        ], true);

        if (method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }

        $counter = new QueryCounter();
        $config->setMiddlewares([new LoggingMiddleware($counter)]);

        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $this->counters[spl_object_id($em)] = $counter;
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        if ($withAudit) {
            (new AuditDoctrineListener(new AuditService($em), $this->subjectProvider()))->register($em);
        }

        return $em;
    }

    private function subjectProvider(): AuditSubjectProviderInterface
    {
        return new class implements AuditSubjectProviderInterface {
            public function getSubject(): AuditSubjectInterface
            {
                return new class implements AuditSubjectInterface {
                    public function toArray(): array
                    {
                        return ['user' => 'benchmark'];
                    }
                };
            }
        };
    }
}
