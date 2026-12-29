The Vivace Admin
================

With the Vivace admin installed, the bundle shows its entries there in two
ways: the history of each audited record, at the record, and the audit log of
all entries, in the menu. Both need no configuration.

The History of a Record
-----------------------

With ``vivace-project/admin-bundle``, every admin whose model class implements
``AuditInterface`` gets the admin's history. The show and the edit page of a
record have a **Revisions** button, which lists the revisions of the record with
their date and author. Each entry of the record is a revision:

* **View Revision** shows the record as it was right after that entry, with the
  fields of the admin's show page (see :doc:`/querying` for what can be
  restored);
* **Compare revision** compares two revisions field by field.

The author of a revision is the user who acted, else the console command, else
the IP address (see :doc:`/subjects-and-context`).

The history is an action of the admin with the permission ``HISTORY``. With the
admin's role security handler, the role is ``ROLE_<ADMIN CODE>_HISTORY``, for
example ``ROLE_ADMIN_ORDER_HISTORY`` for the admin ``admin.order``:

.. code-block:: yaml

    # config/packages/security.yaml
    security:
        role_hierarchy:
            ROLE_SALES:
                - ROLE_ADMIN_ORDER_LIST
                - ROLE_ADMIN_ORDER_VIEW
                - ROLE_ADMIN_ORDER_EDIT
                - ROLE_ADMIN_ORDER_HISTORY

To leave the history out of an admin, set ``audit: false`` in its tag:

.. code-block:: yaml

    # config/services.yaml
    services:
        admin.order:
            class: App\Admin\OrderAdmin
            tags:
                - { name: vivace.admin, model_class: App\Entity\Order, manager_type: orm, audit: false }

The admin uses one history per class. An entity that ``vivace-project/admin-orm-bundle``
already audits through its integration of ``simplethings/entity-audit-bundle``
keeps that history.

.. tip::

    The bundle decides which admins get a history when the container is
    compiled. Clear the cache after an entity of an admin starts or stops
    implementing ``AuditInterface``:

    .. code-block:: terminal

        $ php bin/console cache:clear

The Audit Log
-------------

With ``vivace-project/admin-orm-bundle`` as well, the admin gets the audit log,
an admin of the entries with the code ``vivace_audit.admin.audit_entry``. It
lists every entry, newest first: also those of records deleted since, of events
recorded by hand and of entities without an admin of their own. Its URL is
``/audit-log/list`` below the routes of the admin (route
``admin_vivace_audit_log_list``).

The list shows who acted, the object, the action and when the entry was
recorded. It filters by:

* the identifier of the entry;
* the subject (who acted), the object, the action and the context, each a part
  of the text;
* the data, a part of the text of the state before or after;
* the time the entry was recorded, a range.

The show page of an entry has the object, the action, when the entry was
recorded and when its event happened, the subject and the context, and a table
of every field with its value before and after; the fields that changed are
marked. The table of a create has no column for the state before, the table of
a delete none for the state after. Every value is escaped, and the templates of
the bundle have no inline
styles. The audit log is read only: it has no create, edit, delete or batch
actions.

The texts of the audit log are in the translation domain ``VivaceAuditBundle``,
in English and German.

Menu Groups
~~~~~~~~~~~

The audit log is a menu item with the icon ``fas fa-clock-rotate-left`` in a
menu group of its own, "Audit". An application that configures its menu groups
(``vivace_admin.dashboard.groups``) shows only those, so add the audit log to
one of them, with the icon of its choice:

.. code-block:: yaml

    # config/packages/vivace_admin.yaml
    vivace_admin:
        dashboard:
            groups:
                system:
                    label: System
                    items:
                        - admin.user
                        - { admin: vivace_audit.admin.audit_entry, icon: 'fas fa-clock-rotate-left' }

Roles
~~~~~

With the admin's role security handler, the roles of the audit log are
``ROLE_VIVACE_AUDIT_ADMIN_AUDIT_ENTRY_LIST`` for the list and
``ROLE_VIVACE_AUDIT_ADMIN_AUDIT_ENTRY_VIEW`` for the show page. The audit log
shows the changes of every audited entity, including the data of records the
user may not see in their own admin, so grant these roles only to the people
who may read the whole audit trail.

Turning the Audit Log Off
~~~~~~~~~~~~~~~~~~~~~~~~~

To leave the audit log out, set the option ``admin`` to ``false``. The history
of the records stays:

.. code-block:: yaml

    # config/packages/vivace_audit.yaml
    vivace_audit:
        admin: false

Saving Forms Without Changes
----------------------------

On a database that returns decimals without their trailing zeros, such as
SQLite, saving a form of the admin that leaves a decimal field alone records a
change of that field. The option ``ignore_decimal_notation`` treats such a value
as unchanged, see :ref:`auditing-decimals`.
