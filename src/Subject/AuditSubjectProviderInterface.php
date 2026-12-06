<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Subject;

use Vivace\AuditBundle\Model\AuditSubjectInterface;

/**
 * Resolves the acting subject at the moment an audit entry is written, so the audit listener can live as a long
 * running service instead of being constructed with a fixed subject per request.
 */
interface AuditSubjectProviderInterface
{
    public function getSubject(): AuditSubjectInterface;
}
