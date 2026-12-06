<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\App\Admin;

use Vivace\AdminBundle\Admin\AbstractAdmin;
use Vivace\AdminBundle\Datagrid\ListMapper;

/**
 * An admin of an entity that is audited or not, depending on its tag: Category (not audited) and Comment (audited,
 * with "audit: false").
 *
 * @extends AbstractAdmin<object>
 */
final class PlainAdmin extends AbstractAdmin
{
    protected function configureListFields(ListMapper $list): void
    {
        $list->addIdentifier('id');
    }

    // the test entities are not in an "Entity" namespace, from which the admin would derive its routes
    protected function generateBaseRoutePattern(bool $isChildAdmin = false): string
    {
        return '/'.strtolower(substr(strrchr($this->getClass(), '\\') ?: $this->getClass(), 1));
    }

    protected function generateBaseRouteName(bool $isChildAdmin = false): string
    {
        return 'admin_'.strtolower(substr(strrchr($this->getClass(), '\\') ?: $this->getClass(), 1));
    }
}
