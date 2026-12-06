<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Admin;

use Symfony\Component\Form\Extension\Core\Type\TextType;
use Vivace\AdminBundle\Admin\AbstractAdmin;
use Vivace\AdminBundle\Datagrid\DatagridInterface;
use Vivace\AdminBundle\Datagrid\DatagridMapper;
use Vivace\AdminBundle\Datagrid\ListMapper;
use Vivace\AdminBundle\Datagrid\ProxyQueryInterface;
use Vivace\AdminBundle\Filter\Model\FilterData;
use Vivace\AdminBundle\Route\RouteCollectionInterface;
use Vivace\AdminBundle\Show\ShowMapper;
use Vivace\AdminORMBundle\Datagrid\ProxyQueryInterface as ORMProxyQueryInterface;
use Vivace\AdminORMBundle\Filter\CallbackFilter;
use Vivace\AdminORMBundle\Filter\DateTimeRangeFilter;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\Form\Type\DateTimeRangePickerType;

/**
 * The audit log: every entry of every entity, also of deleted records, explicit entries without a record and entities
 * without an admin of their own. Read only; the role handler's roles are ROLE_VIVACE_AUDIT_ADMIN_AUDIT_ENTRY_LIST and
 * _VIEW.
 *
 * @extends AbstractAdmin<AuditEntry>
 */
class AuditEntryAdmin extends AbstractAdmin
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    protected function configureDefaultSortValues(array &$sortValues): void
    {
        // the id grows with every entry: unlike createdAt, it also orders the entries of the same second
        $sortValues[DatagridInterface::SORT_BY] = 'id';
        $sortValues[DatagridInterface::SORT_ORDER] = 'DESC';

        parent::configureDefaultSortValues($sortValues);
    }

    protected function configureDatagridFilters(DatagridMapper $filter): void
    {
        $filter
            ->add('id', null, [
                'label' => 'audit.admin.filter.id',
            ])
            ->add('subject', CallbackFilter::class, [
                'label' => 'audit.admin.filter.subject',
                'callback' => self::textFilter('subject'),
                'field_type' => TextType::class,
            ])
            ->add('object', CallbackFilter::class, [
                'label' => 'audit.admin.filter.object',
                'callback' => self::textFilter('object'),
                'field_type' => TextType::class,
            ])
            ->add('action', null, [
                'label' => 'audit.admin.filter.action',
            ])
            ->add('context', CallbackFilter::class, [
                'label' => 'audit.admin.filter.context',
                'callback' => self::textFilter('context'),
                'field_type' => TextType::class,
            ])
            ->add('data', CallbackFilter::class, [
                'label' => 'audit.admin.filter.data',
                'callback' => static function (ProxyQueryInterface $query, string $alias, string $field, FilterData $data): bool {
                    $value = $data->getValue();
                    if (!$data->hasValue() || !\is_string($value) || !$query instanceof ORMProxyQueryInterface) {
                        return false;
                    }

                    // One condition for both columns, combined with the other filters by AND: a bare orWhere() would
                    // turn every other filter into an alternative.
                    $builder = $query->getQueryBuilder();
                    $builder
                        ->andWhere($builder->expr()->orX($alias.'.dataOld LIKE :data', $alias.'.dataNew LIKE :data'))
                        ->setParameter('data', '%'.$value.'%')
                    ;

                    return true;
                },
                'field_type' => TextType::class,
            ])
            ->add('createdAt', DateTimeRangeFilter::class, [
                'label' => 'audit.admin.label.createdAt',
                'field_type' => DateTimeRangePickerType::class,
                'field_options' => [
                    'field_options' => [
                        'format' => 'yyyy-MM-dd HH:mm:ss',
                    ],
                ],
            ])
        ;
    }

    protected function configureListFields(ListMapper $list): void
    {
        $list
            ->add('id', null, [
                'label' => 'audit.admin.label.id',
            ])
            ->add('subject', null, [
                'label' => 'audit.admin.label.author',
                'template' => '@VivaceAudit/list_author.html.twig',
                'sortable' => false,
            ])
            ->add('object', null, [
                'label' => 'audit.admin.label.object',
            ])
            ->add('action', null, [
                'label' => 'audit.admin.label.action',
            ])
            ->add('createdAt', null, [
                'label' => 'audit.admin.label.createdAt',
                'format' => self::DATE_FORMAT,
            ])
            ->add(ListMapper::NAME_ACTIONS, null, [
                'label' => 'audit.admin.label.actions',
                'actions' => [
                    'show' => [],
                ],
            ]);
    }

    protected function configureShowFields(ShowMapper $show): void
    {
        $show
            ->with('general', [
                'label' => 'audit.admin.title.general',
                'class' => 'col-md-12',
            ])
            ->add('object', null, [
                'label' => 'audit.admin.label.object',
            ])
            ->add('action', null, [
                'label' => 'audit.admin.label.action',
            ])
            ->add('createdAt', null, [
                'label' => 'audit.admin.label.createdAt',
                'format' => self::DATE_FORMAT,
            ])
            ->add('originatedAt', null, [
                'label' => 'audit.admin.label.originatedAt',
                'format' => self::DATE_FORMAT,
            ])
            ->add('subject', null, [
                'label' => 'audit.admin.label.subject',
                'template' => '@VivaceAudit/show_values.html.twig',
            ])
            ->add('context', null, [
                'label' => 'audit.admin.label.context',
                'template' => '@VivaceAudit/show_values.html.twig',
            ])
            ->add('dataNew', null, [
                'label' => 'audit.admin.label.data',
                'template' => '@VivaceAudit/show_changes.html.twig',
            ])
            ->end()
        ;
    }

    public function configureBatchActions(array $actions): array
    {
        return [];
    }

    protected function configureRoutes(RouteCollectionInterface $collection): void
    {
        $collection->clearExcept(['list', 'show']);
    }

    // /admin/audit-log/list rather than the path the admin derives from the class (vivace/audit/auditentry)
    protected function generateBaseRoutePattern(bool $isChildAdmin = false): string
    {
        return '/audit-log';
    }

    protected function generateBaseRouteName(bool $isChildAdmin = false): string
    {
        return 'admin_vivace_audit_log';
    }

    /**
     * A filter for the text of a column, for a JSON column a LIKE on the stored JSON.
     *
     * @return \Closure(ProxyQueryInterface<object>, string, string, FilterData): bool
     */
    private static function textFilter(string $column): \Closure
    {
        return static function (ProxyQueryInterface $query, string $alias, string $field, FilterData $data) use ($column): bool {
            $value = $data->getValue();
            if (!$data->hasValue() || !\is_string($value) || '' === $value || !$query instanceof ORMProxyQueryInterface) {
                return false;
            }

            $query->getQueryBuilder()
                ->andWhere($alias.'.'.$column.' LIKE :'.$column)
                ->setParameter($column, '%'.$value.'%');

            return true;
        };
    }
}
