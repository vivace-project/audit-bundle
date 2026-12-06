<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Vivace\AdminBundle\Model\AuditManager;
use Vivace\AuditBundle\Admin\AuditReader;
use Vivace\AuditBundle\DependencyInjection\RegisterAuditReaderPass;
use Vivace\AuditBundle\Tests\Fixtures\Article;
use Vivace\AuditBundle\Tests\Fixtures\Category;
use Vivace\AuditBundle\Tests\Fixtures\Comment;
use Vivace\AuditBundle\Tests\Fixtures\Setting;

final class RegisterAuditReaderPassTest extends TestCase
{
    public function testTheModelClassesOfAuditedEntitiesGetTheReader(): void
    {
        $container = $this->container();
        $this->admin($container, 'article', Article::class);
        $this->admin($container, 'category', Category::class);
        $this->admin($container, 'comment', Comment::class, ['audit' => false]);
        $this->admin($container, 'setting', '%setting_class%');
        $container->setParameter('setting_class', Setting::class);

        (new RegisterAuditReaderPass())->process($container);

        self::assertSame([['setReader', [RegisterAuditReaderPass::READER, [Article::class, Setting::class]]]], $container->getDefinition('vivace.admin.audit.manager')->getMethodCalls());
    }

    /**
     * Only one reader per class: a class that EntityAudit already serves (the ORM admin's pass ran first) keeps it.
     */
    public function testAClassThatAnotherReaderServesKeepsIt(): void
    {
        $container = $this->container();
        $container->getDefinition('vivace.admin.audit.manager')->addMethodCall('setReader', ['vivace.admin.audit.orm.reader', [Article::class]]);
        $this->admin($container, 'article', Article::class);
        $this->admin($container, 'setting', Setting::class);

        (new RegisterAuditReaderPass())->process($container);

        self::assertSame([
            ['setReader', ['vivace.admin.audit.orm.reader', [Article::class]]],
            ['setReader', [RegisterAuditReaderPass::READER, [Setting::class]]],
        ], $container->getDefinition('vivace.admin.audit.manager')->getMethodCalls());
    }

    public function testNothingIsRegisteredWithoutAnAuditedAdmin(): void
    {
        $container = $this->container();
        $this->admin($container, 'category', Category::class);

        (new RegisterAuditReaderPass())->process($container);

        self::assertSame([], $container->getDefinition('vivace.admin.audit.manager')->getMethodCalls());
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition('vivace.admin.audit.manager', new Definition(AuditManager::class));
        $container->setDefinition(RegisterAuditReaderPass::READER, new Definition(AuditReader::class));

        return $container;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function admin(ContainerBuilder $container, string $name, string $class, array $attributes = []): void
    {
        $container->register('admin.'.$name)->addTag('vivace.admin', ['model_class' => $class, 'manager_type' => 'orm'] + $attributes);
    }
}
