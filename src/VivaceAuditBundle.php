<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Vivace\AdminBundle\VivaceAdminBundle;
use Vivace\AdminORMBundle\VivaceAdminORMBundle;
use Vivace\AuditBundle\Admin\AuditEntryAdmin;
use Vivace\AuditBundle\Admin\AuditReader;
use Vivace\AuditBundle\Command\ArchiveCommand;
use Vivace\AuditBundle\DependencyInjection\RegisterAuditReaderPass;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\EventListener\AuditContextHeaderListener;
use Vivace\AuditBundle\EventListener\AuditDoctrineListener;
use Vivace\AuditBundle\EventListener\AuditSubjectScopeListener;
use Vivace\AuditBundle\Repository\AuditEntryRepository;
use Vivace\AuditBundle\Service\AuditHistory;
use Vivace\AuditBundle\Service\AuditService;
use Vivace\AuditBundle\Subject\AuditSubjectProviderInterface;
use Vivace\AuditBundle\Subject\RequestAuditSubjectProvider;
use Vivace\AuditBundle\Twig\AuditExtension;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Records an audit trail of the Doctrine entities that implement Model\AuditInterface: entities opt in through the
 * interface, and #[AuditIgnore] and #[AuditMask] set how single fields are treated.
 *
 * With the Vivace admin, the records of audited entities get their history, and with its ORM adapter the admin also
 * gets the audit log of all entries ("admin: false" leaves it out).
 */
final class VivaceAuditBundle extends AbstractBundle
{
    /** Service id and code of the audit log in the admin; the role handler's roles derive from it. */
    public const ADMIN = 'vivace_audit.admin.audit_entry';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('admin')
                    ->info('Whether the Vivace admin shows the audit log of all entries (needs vivace-project/admin-orm-bundle). The history of the records does not depend on it.')
                    ->defaultTrue()
                ->end()
                ->booleanNode('ignore_decimal_notation')
                    ->info('Whether a decimal that only changes its notation ("10.5" to "10.50") is no change. Doctrine compares decimals as strings, and SQLite returns them without trailing zeros, so there saving a form that leaves a decimal alone counts as a change.')
                    ->defaultFalse()
                ->end()
            ->end();
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // The entities are mapped with PHP attributes; the application needs no mapping configuration for them.
        $container->addCompilerPass(DoctrineOrmMappingsPass::createAttributeMappingDriver(
            ['Vivace\AuditBundle\Entity'],
            [__DIR__.'/Entity'],
        ));

        // after the ORM admin's pass (priority 0), whose EntityAudit reader keeps the classes it serves
        $container->addCompilerPass(new RegisterAuditReaderPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $services->set(AuditService::class)
            ->args([service('doctrine.orm.entity_manager')]);

        // The security token storage is optional, so the bundle works without symfony/security and on the CLI.
        $services->set(RequestAuditSubjectProvider::class)
            ->args([
                service(AuditService::class),
                service('request_stack'),
                service('security.token_storage')->nullOnInvalid(),
            ]);
        $services->alias(AuditSubjectProviderInterface::class, RequestAuditSubjectProvider::class);

        $services->set(AuditContextHeaderListener::class)
            ->tag('kernel.event_listener', ['event' => 'kernel.controller', 'method' => 'onController']);

        // Names the CLI subject after the running command and resets the subject override at the end of a request or
        // command, so it does not leak into the next one of a long-running process.
        $services->set(AuditSubjectScopeListener::class)
            ->args([
                service(AuditService::class),
                service(RequestAuditSubjectProvider::class),
            ])
            ->tag('kernel.event_listener', ['event' => 'console.command', 'method' => 'onConsoleCommand'])
            ->tag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'onScopeEnd'])
            ->tag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'onScopeEnd']);

        // One doctrine.event_listener tag per event: doctrine-bundle 2.13 removed the doctrine.event_subscriber tag and
        // ignores it silently, so auditing would never run.
        $services->set(AuditDoctrineListener::class)
            ->args([
                service(AuditService::class),
                service(AuditSubjectProviderInterface::class),
                service('request_stack')->nullOnInvalid(),
                true === ($config['ignore_decimal_notation'] ?? false),
            ])
            ->tag('doctrine.event_listener', ['event' => 'preFlush'])
            ->tag('doctrine.event_listener', ['event' => 'onFlush'])
            ->tag('doctrine.event_listener', ['event' => 'postPersist'])
            ->tag('doctrine.event_listener', ['event' => 'postFlush'])
            ->tag('doctrine.event_listener', ['event' => 'onClear']);

        $services->set(ArchiveCommand::class)
            ->args([service('doctrine.orm.entity_manager')])
            ->tag('console.command', ['command' => 'vivace:audit:archive']);

        $services->set(AuditEntryRepository::class)
            ->args([service('doctrine')])
            ->tag('doctrine.repository_service');

        $services->set(AuditHistory::class)
            ->args([service('doctrine.orm.entity_manager')]);

        $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];
        $bundles = \is_array($bundles) ? $bundles : [];

        if (!\in_array(VivaceAdminBundle::class, $bundles, true)) {
            return;
        }

        $services->set(RegisterAuditReaderPass::READER, AuditReader::class)
            ->args([service(AuditHistory::class)])
            ->tag('vivace.admin.audit_reader');

        $services->set(AuditExtension::class)
            ->args([service(AuditHistory::class)])
            ->tag('twig.extension');

        if (true === ($config['admin'] ?? true) && \in_array(VivaceAdminORMBundle::class, $bundles, true)) {
            $services->set(self::ADMIN, AuditEntryAdmin::class)
                ->tag('vivace.admin', [
                    'model_class' => AuditEntry::class,
                    'manager_type' => 'orm',
                    'group' => 'audit.admin.menu.group',
                    'label' => 'audit.admin.menu.log',
                    'translation_domain' => 'VivaceAuditBundle',
                    // "icon" is the icon of the group "Audit", "item_icon" the one of the menu item "Audit log"
                    'icon' => 'fas fa-history',
                    'item_icon' => 'fas fa-clock-rotate-left',
                ]);
        }
    }
}
