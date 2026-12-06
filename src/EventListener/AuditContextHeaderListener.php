<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\EventListener;

use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Vivace\AuditBundle\Attribute\AuditContextHeader;

/**
 * Reads #[AuditContextHeader] attributes off the resolved controller/action, captures the named headers (trimmed and
 * truncated multibyte-safe) and stashes the resulting context on the request, where AuditDoctrineListener reads it at
 * flush time. Any other code may set the same request attribute to contribute its own context.
 *
 * @internal
 */
final class AuditContextHeaderListener
{
    /** Request attribute holding the resolved context for the current request. */
    public const REQUEST_ATTRIBUTE = '_audit_context';

    /** Captured header values are truncated to this length so a client can never bloat the entry. */
    public const MAX_HEADER_VALUE_LENGTH = 255;

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $context = [];

        foreach ($event->getAttributes(AuditContextHeader::class) as $attribute) {
            $value = trim((string) $request->headers->get($attribute->header, ''));

            if ('' !== $value) {
                $context[$attribute->as ?? $attribute->header] = mb_substr($value, 0, self::MAX_HEADER_VALUE_LENGTH);
            }
        }

        if ([] !== $context) {
            $request->attributes->set(self::REQUEST_ATTRIBUTE, $context);
        }
    }
}
