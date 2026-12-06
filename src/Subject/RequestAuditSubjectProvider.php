<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Subject;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Vivace\AuditBundle\Model\AuditCommandSubject;
use Vivace\AuditBundle\Model\AuditSubjectInterface;
use Vivace\AuditBundle\Service\AuditService;

/**
 * Default provider: derives the subject from the current HTTP request + security token when there is one, and falls
 * back to a command subject on the CLI. An explicit override always wins, for example a console command that wants to name
 * itself via setSubject(). The token storage is optional so the bundle does not hard-depend on symfony/security.
 */
final class RequestAuditSubjectProvider implements AuditSubjectProviderInterface
{
    private ?AuditSubjectInterface $override = null;

    public function __construct(
        private AuditService $auditService,
        private RequestStack $requestStack,
        private ?TokenStorageInterface $tokenStorage = null,
    ) {
    }

    public function setSubject(?AuditSubjectInterface $subject): void
    {
        $this->override = $subject;
    }

    /**
     * Clear the per-scope override. Called at the end of a request / console command so a long-running process
     * (Messenger worker, RoadRunner, ...) does not carry an override set for one unit of work into the next.
     */
    public function reset(): void
    {
        $this->override = null;
    }

    public function getSubject(): AuditSubjectInterface
    {
        if (null !== $this->override) {
            return $this->override;
        }

        $request = $this->requestStack->getCurrentRequest();

        if (null !== $request) {
            return $this->auditService->buildSubjectFromRequest($request, $this->tokenStorage?->getToken()?->getUser());
        }

        return new AuditCommandSubject();
    }
}
