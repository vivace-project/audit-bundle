<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\App;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Knp\Bundle\MenuBundle\KnpMenuBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\UX\StimulusBundle\StimulusBundle;
use Vivace\AdminBundle\VivaceAdminBundle;
use Vivace\AdminORMBundle\VivaceAdminORMBundle;
use Vivace\AuditBundle\Tests\App\Admin\ArticleAdmin;
use Vivace\AuditBundle\Tests\App\Admin\PlainAdmin;
use Vivace\AuditBundle\Tests\Fixtures\Article;
use Vivace\AuditBundle\Tests\Fixtures\Category;
use Vivace\AuditBundle\Tests\Fixtures\Comment;
use Vivace\AuditBundle\VivaceAuditBundle;
use Vivace\BlockBundle\VivaceBlockBundle;
use Vivace\Exporter\Bridge\Symfony\VivaceExporterBundle;
use Vivace\Form\Bridge\Symfony\VivaceFormBundle;
use Vivace\Twig\Bridge\Symfony\VivaceTwigBundle;

/**
 * The bundle with the Vivace admin and its ORM adapter, on SQLite, with the user "alice" (HTTP basic, password as the
 * name): admins of articles (audited), categories (not audited) and comments (audited, but "audit: false"). In the
 * environment "nolog" the audit log is turned off.
 */
final class AdminKernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle();
        yield new KnpMenuBundle();
        yield new StimulusBundle();
        yield new VivaceTwigBundle();
        yield new VivaceFormBundle();
        yield new VivaceBlockBundle();
        yield new VivaceAdminBundle();
        yield new VivaceAdminORMBundle();
        yield new VivaceExporterBundle();
        yield new VivaceAuditBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return $this->varDir().'/cache';
    }

    public function getLogDir(): string
    {
        return $this->varDir().'/log';
    }

    /**
     * One directory per checkout: a container cached by another checkout points to that checkout's vendor/.
     */
    private function varDir(): string
    {
        return sys_get_temp_dir().'/vivace-audit-bundle-'.hash('xxh128', __DIR__).'/admin-'.$this->environment;
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'php_errors' => ['log' => true],
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'csrf_protection' => true,
            'form' => true,
            'validation' => true,
            'property_access' => true,
            'assets' => [],
            'default_locale' => 'en',
            'translator' => ['fallbacks' => ['en']],
        ]);

        $container->extension('twig', ['strict_variables' => true]);

        $container->extension('security', [
            'password_hashers' => [InMemoryUser::class => 'plaintext'],
            'providers' => ['in_memory' => ['memory' => ['users' => [
                'alice' => ['password' => 'alice', 'roles' => ['ROLE_ADMIN']],
            ]]]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'in_memory', 'http_basic' => ['realm' => 'Audit test app']]],
            'access_control' => [['path' => '^/admin', 'roles' => 'ROLE_ADMIN']],
        ]);

        $container->extension('doctrine', [
            'dbal' => ['url' => 'sqlite:///'.$this->varDir().'/data.db'],
            'orm' => [
                'mappings' => [
                    'Fixtures' => [
                        'type' => 'attribute',
                        'dir' => \dirname(__DIR__).'/Fixtures',
                        'prefix' => 'Vivace\AuditBundle\Tests\Fixtures',
                        'is_bundle' => false,
                    ],
                ],
            ],
        ]);

        $container->extension('vivace_admin', [
            'title' => 'Audit test app',
            'security' => ['handler' => 'vivace.admin.security.handler.noop'],
        ]);

        $container->extension('vivace_block', [
            'blocks' => ['vivace.admin.block.admin_list' => ['contexts' => ['admin']]],
        ]);

        if ('nolog' === $this->environment) {
            $container->extension('vivace_audit', ['admin' => false]);
        }

        $services = $container->services();

        $services->set('app.admin.article', ArticleAdmin::class)
            ->tag('vivace.admin', ['model_class' => Article::class, 'manager_type' => 'orm', 'label' => 'Articles']);
        $services->set('app.admin.category', PlainAdmin::class)
            ->tag('vivace.admin', ['model_class' => Category::class, 'manager_type' => 'orm', 'label' => 'Categories']);
        $services->set('app.admin.comment', PlainAdmin::class)
            ->tag('vivace.admin', ['model_class' => Comment::class, 'manager_type' => 'orm', 'label' => 'Comments', 'audit' => false]);

        // the tests read the database through the entity manager
        $services->alias('test.entity_manager', 'doctrine.orm.entity_manager')->public();

        // a 404 of a test is no news on the console
        $services->set('logger', NullLogger::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@VivaceAdminBundle/Resources/config/routing/vivace_admin.php')->prefix('/admin');
        $routes->import('.', 'vivace_admin')->prefix('/admin');
    }
}
