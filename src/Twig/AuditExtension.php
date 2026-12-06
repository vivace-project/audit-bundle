<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Vivace\AuditBundle\Service\AuditHistory;

/**
 * Functions for the templates of the audit log: the changes of an entry in a readable form, who acted, a value of the
 * subject or the context.
 *
 * @internal
 */
final class AuditExtension extends AbstractExtension
{
    public function __construct(private readonly AuditHistory $history)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('vivace_audit_changes', $this->history->changes(...)),
            new TwigFunction('vivace_audit_author', $this->history->author(...)),
            new TwigFunction('vivace_audit_plain', $this->history->plain(...)),
        ];
    }
}
