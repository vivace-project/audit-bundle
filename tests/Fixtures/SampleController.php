<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\Fixtures;

use Vivace\AuditBundle\Attribute\AuditContextHeader;

class SampleController
{
    #[AuditContextHeader(header: 'x-audit-context', as: 'onBehalfOf')]
    public function withHeader(): void
    {
    }

    public function plain(): void
    {
    }
}
