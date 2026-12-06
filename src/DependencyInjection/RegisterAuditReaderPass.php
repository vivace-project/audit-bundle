<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vivace\AuditBundle\Model\AuditInterface;

/**
 * Hands the admin's audit manager the classes the bundle's reader serves: the model classes of every admin whose
 * entity implements AuditInterface, unless its tag says "audit: false". The admin then shows "History" for them.
 *
 * The manager asks one reader per class. A class that another reader already serves (EntityAudit through the ORM
 * admin, which an application configures per entity) keeps that reader, so the pass runs after the ORM admin's.
 *
 * @internal
 */
final class RegisterAuditReaderPass implements CompilerPassInterface
{
    public const READER = 'vivace_audit.admin.audit_reader';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('vivace.admin.audit.manager') || !$container->hasDefinition(self::READER)) {
            return;
        }

        $manager = $container->getDefinition('vivace.admin.audit.manager');

        $taken = [];
        foreach ($manager->getMethodCalls() as $call) {
            if (\is_array($call) && 'setReader' === ($call[0] ?? null) && \is_array($call[1] ?? null) && \is_array($call[1][1] ?? null)) {
                array_push($taken, ...array_values($call[1][1]));
            }
        }

        $classes = [];

        foreach ($container->findTaggedServiceIds('vivace.admin') as $tags) {
            foreach ($tags as $attributes) {
                if (!\is_array($attributes)) {
                    continue;
                }

                $class = $container->getParameterBag()->resolveValue($attributes['model_class'] ?? null);

                if (\is_string($class) && is_subclass_of($class, AuditInterface::class) && false !== ($attributes['audit'] ?? true) && !\in_array($class, $taken, true)) {
                    $classes[] = $class;
                }
            }
        }

        if ([] !== $classes) {
            $manager->addMethodCall('setReader', [self::READER, array_values(array_unique($classes))]);
        }
    }
}
