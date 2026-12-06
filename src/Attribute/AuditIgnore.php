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
 * Marks a property as excluded from change detection (housekeeping columns like lastSeen): a change to only ignored
 * properties produces no audit entry. The value is still logged when another property triggers an entry.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class AuditIgnore
{
}
