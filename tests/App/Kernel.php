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
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Vivace\AuditBundle\VivaceAuditBundle;

/**
 * The bundle as an application loads it: FrameworkBundle, DoctrineBundle on in-memory SQLite and the test entities.
 */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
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
        return sys_get_temp_dir().'/vivace-audit-bundle-'.hash('xxh128', __DIR__).'/'.$this->environment;
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'test',
            'http_method_override' => false,
            'php_errors' => ['log' => true],
        ]);

        $container->extension('doctrine', [
            'dbal' => ['url' => 'sqlite:///:memory:'],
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
    }
}
