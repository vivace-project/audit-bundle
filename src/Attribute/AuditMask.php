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
 * Marks a property whose value must never reach the audit log in clear text; it is replaced by AuditService::MASK in
 * both the old and new snapshot. The change itself is still recorded; only the value is hidden.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class AuditMask
{
}
