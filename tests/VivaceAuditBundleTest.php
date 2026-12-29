<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vivace\AdminBundle\VivaceAdminBundle;
use Vivace\AdminORMBundle\VivaceAdminORMBundle;
use Vivace\AuditBundle\Admin\AuditReader;
use Vivace\AuditBundle\Command\ArchiveCommand;
use Vivace\AuditBundle\DependencyInjection\RegisterAuditReaderPass;
use Vivace\AuditBundle\EventListener\AuditContextHeaderListener;
use Vivace\AuditBundle\EventListener\AuditDoctrineListener;
use Vivace\AuditBundle\Service\AuditService;
use Vivace\AuditBundle\Subject\AuditSubjectProviderInterface;
use Vivace\AuditBundle\Subject\RequestAuditSubjectProvider;
use Vivace\AuditBundle\Twig\AuditExtension;
use Vivace\AuditBundle\VivaceAuditBundle;

final class VivaceAuditBundleTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = $this->load([]);
    }

    public function testDecimalNotationCountsAsAChangeUnlessConfigured(): void
    {
        self::assertFalse($this->container->getDefinition(AuditDoctrineListener::class)->getArgument(3));
        self::assertTrue($this->load([], ['ignore_decimal_notation' => true])->getDefinition(AuditDoctrineListener::class)->getArgument(3));
    }

    public function testWithoutTheAdminThereIsNeitherHistoryNorLog(): void
    {
        self::assertFalse($this->container->hasDefinition(RegisterAuditReaderPass::READER));
        self::assertFalse($this->container->hasDefinition(AuditExtension::class));
        self::assertFalse($this->container->hasDefinition(VivaceAuditBundle::ADMIN));
    }

    public function testWithTheAdminTheRecordsHaveAHistory(): void
    {
        $container = $this->load([VivaceAdminBundle::class]);

        self::assertSame(AuditReader::class, $container->getDefinition(RegisterAuditReaderPass::READER)->getClass());
        self::assertTrue($container->getDefinition(RegisterAuditReaderPass::READER)->hasTag('vivace.admin.audit_reader'));
        self::assertFalse($container->hasDefinition(VivaceAuditBundle::ADMIN), 'the log needs the ORM admin');
    }

    public function testWithTheOrmAdminThereIsTheLogUnlessItIsTurnedOff(): void
    {
        $bundles = [VivaceAdminBundle::class, VivaceAdminORMBundle::class];

        self::assertTrue($this->load($bundles)->getDefinition(VivaceAuditBundle::ADMIN)->hasTag('vivace.admin'));
        self::assertFalse($this->load($bundles, ['admin' => false])->hasDefinition(VivaceAuditBundle::ADMIN));
    }

    public function testTheLogHasAnIconInTheMenu(): void
    {
        $tag = $this->load([VivaceAdminBundle::class, VivaceAdminORMBundle::class])->getDefinition(VivaceAuditBundle::ADMIN)->getTag('vivace.admin')[0];

        self::assertSame('fas fa-history', $tag['icon'], 'the group "Audit"');
        self::assertSame('fas fa-clock-rotate-left', $tag['item_icon'], 'the menu item "Audit log", without it the default icon');
    }

    public function testTheConfigurationRootIsVivaceAudit(): void
    {
        self::assertSame('vivace_audit', (new VivaceAuditBundle())->getContainerExtension()?->getAlias());
    }

    public function testCoreServicesAreRegistered(): void
    {
        self::assertTrue($this->container->hasDefinition(AuditService::class));
        self::assertTrue($this->container->hasDefinition(RequestAuditSubjectProvider::class));
        self::assertTrue($this->container->hasAlias(AuditSubjectProviderInterface::class));
        self::assertTrue($this->container->hasDefinition(AuditDoctrineListener::class));
    }

    public function testContextHeaderListenerIsRegisteredForKernelController(): void
    {
        $tags = $this->container->getDefinition(AuditContextHeaderListener::class)->getTag('kernel.event_listener');

        self::assertNotEmpty($tags);
        self::assertSame('kernel.controller', $tags[0]['event']);
    }

    public function testListenerIsRegisteredForEachDoctrineEvent(): void
    {
        $tags = $this->container->getDefinition(AuditDoctrineListener::class)->getTags();

        // doctrine-bundle 2.13 removed the doctrine.event_subscriber tag and ignores it silently: auditing would never
        // run. One doctrine.event_listener tag per event instead.
        self::assertArrayNotHasKey('doctrine.event_subscriber', $tags, 'The removed subscriber tag must not be used');
        self::assertArrayHasKey('doctrine.event_listener', $tags);

        $events = array_column($tags['doctrine.event_listener'], 'event');
        self::assertEqualsCanonicalizing(['preFlush', 'onFlush', 'postPersist', 'postFlush', 'onClear'], $events);
    }

    public function testListenedEventsMatchTheListenerMethods(): void
    {
        // doctrine.event_listener calls the method named after the event.
        $events = array_column(
            $this->container->getDefinition(AuditDoctrineListener::class)->getTag('doctrine.event_listener'),
            'event',
        );

        foreach ($events as $event) {
            self::assertTrue(
                method_exists(AuditDoctrineListener::class, $event),
                \sprintf('Listener method %s() is missing for the tagged event', $event),
            );
        }
    }

    public function testTheArchiveCommandIsNamedAfterVivace(): void
    {
        $tags = $this->container->getDefinition(ArchiveCommand::class)->getTag('console.command');

        self::assertSame('vivace:audit:archive', $tags[0]['command']);
    }

    /**
     * @param list<class-string>   $bundles
     * @param array<string, mixed> $config
     */
    private function load(array $bundles, array $config = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.bundles', array_combine(array_map(static fn (string $class): string => substr(strrchr($class, '\\') ?: $class, 1), $bundles), $bundles));

        $extension = (new VivaceAuditBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([] === $config ? [] : [$config], $container);

        return $container;
    }
}
