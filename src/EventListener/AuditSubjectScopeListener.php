<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\EventListener;

use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Vivace\AuditBundle\Service\AuditService;
use Vivace\AuditBundle\Subject\RequestAuditSubjectProvider;

/**
 * Keeps the acting subject scoped to a single unit of work:
 *  - on a console command, names the default CLI subject after the running command (so command audits aren't anonymous);
 *  - at the end of a request or command, resets the provider override, so a long-running process does not leak a
 *    subject set for one request/message into the next.
 *
 * App code may still call {@see RequestAuditSubjectProvider::setSubject()} afterwards to override this.
 *
 * @internal
 */
final class AuditSubjectScopeListener
{
    public function __construct(
        private AuditService $auditService,
        private RequestAuditSubjectProvider $provider,
    ) {
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();

        if (null !== $command) {
            $this->provider->setSubject($this->auditService->buildSubjectFromCommand($command));
        }
    }

    public function onScopeEnd(): void
    {
        $this->provider->reset();
    }
}
