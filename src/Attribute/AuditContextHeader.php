<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Attribute;

/**
 * Opt a controller (class) or action (method) into recording an HTTP header into the audit entry's `context`. The
 * value is stored under `context[$as]` (defaults to the header name). It is client-controlled data, kept separate from
 * the authenticated subject.
 *
 *   #[AuditContextHeader(header: 'x-audit-context', as: 'onBehalfOf')]
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class AuditContextHeader
{
    public function __construct(
        public string $header,
        public ?string $as = null,
    ) {
    }
}
