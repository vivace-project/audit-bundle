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
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Vivace\AuditBundle\Model\AuditAction;
use Vivace\AuditBundle\Repository\AuditEntryRepository;
use Vivace\AuditBundle\Tests\App\Kernel;
use Vivace\AuditBundle\Tests\Fixtures\Article;

/**
 * The bundle through doctrine-bundle, as an application uses it: the mapping of the entries, the listener tags, the
 * repository service and the command.
 */
final class KernelTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    public function testAChangeOfAnAuditedEntityIsRecorded(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $article = new Article('Draft');
        $entityManager->persist($article);
        $entityManager->flush();
        $article->setTitle('Published');
        $entityManager->flush();

        $repository = self::getContainer()->get(AuditEntryRepository::class);
        self::assertInstanceOf(AuditEntryRepository::class, $repository);
        $entries = $repository->findByObject(Article::class.': '.$article->getId());

        self::assertSame([AuditAction::Update->value, AuditAction::Create->value], array_map(static fn ($entry): string => $entry->getAction(), $entries));
        self::assertSame('Draft', $entries[0]->getDataOld()['title']);
        self::assertSame('Published', $entries[0]->getDataNew()['title']);
    }

    public function testTheArchiveCommandIsRegistered(): void
    {
        $application = new Application(self::bootKernel());

        self::assertTrue($application->has('vivace:audit:archive'));
    }
}
