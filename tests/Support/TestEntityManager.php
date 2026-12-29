<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\Support;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\HttpFoundation\RequestStack;
use Vivace\AuditBundle\EventListener\AuditDoctrineListener;
use Vivace\AuditBundle\Model\AuditSubjectInterface;
use Vivace\AuditBundle\Service\AuditService;
use Vivace\AuditBundle\Subject\AuditSubjectProviderInterface;

/**
 * An entity manager on in-memory SQLite with the bundle's entities, the test fixtures and the audit listener, without
 * a container.
 */
final class TestEntityManager
{
    public static function create(?QueryCounter $queries = null, ?RequestStack $requestStack = null, string $user = 'tester', bool $ignoreDecimalNotation = false): EntityManagerInterface
    {
        $em = self::withoutAudit($queries);

        (new AuditDoctrineListener(new AuditService($em), self::subjects($user), $requestStack, $ignoreDecimalNotation))->register($em);

        return $em;
    }

    /**
     * The same entity manager without the audit listener: what Doctrine writes on its own.
     */
    public static function withoutAudit(?QueryCounter $queries = null): EntityManagerInterface
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([
            \dirname(__DIR__, 2).'/src/Entity',
            \dirname(__DIR__).'/Fixtures',
        ], true);

        // ORM 3 on PHP 8.4: native lazy objects, so no particular symfony/var-exporter is needed
        if (method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }

        if (null !== $queries) {
            $config->setMiddlewares([new LoggingMiddleware($queries)]);
        }

        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        return $em;
    }

    public static function subjects(string $user): AuditSubjectProviderInterface
    {
        return new class($user) implements AuditSubjectProviderInterface {
            public function __construct(private readonly string $user)
            {
            }

            public function getSubject(): AuditSubjectInterface
            {
                return new class($this->user) implements AuditSubjectInterface {
                    public function __construct(private readonly string $user)
                    {
                    }

                    public function toArray(): array
                    {
                        return ['user' => $this->user];
                    }
                };
            }
        };
    }
}
