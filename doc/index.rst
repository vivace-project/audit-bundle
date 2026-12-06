VivaceAuditBundle
=================

VivaceAuditBundle records an audit trail of the changes of your Doctrine
entities. Every create, update and delete of an entity you opt in is stored as
an entry: who acted, which record, what happened, and the whole state of the
record before and after the change. Entries never change once they are written.

With the Vivace admin, every audited record gets its history (its revisions,
each revision as the record was then, and two revisions compared), and the admin
gets an audit log of all entries, also of records deleted since. The bundle
works without the admin as well, in any Symfony application with Doctrine ORM.

Table of Contents
-----------------

* :doc:`Auditing Entities </auditing-entities>` (the marker interface, what is
  recorded and when, relations and collections, decimals)
* :doc:`What an Entry Stores </entries>` (the object, the action, the state
  before and after, references to related records, the tables)
* :doc:`Ignoring and Masking Fields </ignoring-and-masking>` (``AuditIgnore``,
  ``AuditMask``)
* :doc:`Subjects and Context </subjects-and-context>` (who acted, naming the
  subject yourself, HTTP headers and other context)
* :doc:`Recording Events Explicitly </recording-events>` (``AuditService``,
  isolated entries, events that happened earlier, files)
* :doc:`Querying the Audit Trail </querying>` (``AuditEntryRepository``,
  ``AuditHistory``, a record as it was then)
* :doc:`The Vivace Admin </admin>` (history of a record, the audit log, menu
  groups, roles)
* :doc:`Archiving Entries </archiving>` (exporting and deleting old entries)
* :doc:`Limitations </limitations>` (``Collection::clear()``, changes outside the
  unit of work, inherited properties)
* :doc:`Configuration Reference </configuration>` (all options and their
  defaults)

Technical Requirements
----------------------

VivaceAuditBundle requires the following:

* PHP 8.2 or higher;
* Symfony 7.4 or 8.x;
* Doctrine ORM 2.20 or higher, or 3.3 or higher, with DoctrineBundle 2.13 or
  higher.

Optional:

* Symfony's security (SecurityBundle): the user who acted is recorded with each
  entry;
* ``vivace-project/admin-bundle`` and ``vivace-project/admin-orm-bundle``: the
  history of the records and the audit log in the Vivace admin.

Installation
------------

Run the following command to install the bundle in your application:

.. code-block:: terminal

    $ composer require vivace-project/audit-bundle

If you use `Symfony Flex`_, the bundle is registered. Otherwise, register it in
the ``config/bundles.php`` file of your application::

    // config/bundles.php
    return [
        // ...
        Vivace\AuditBundle\VivaceAuditBundle::class => ['all' => true],
    ];

Creating the Tables
~~~~~~~~~~~~~~~~~~~

The bundle maps its two entities itself; your Doctrine configuration needs no
mapping for them. Create their tables, ``audit_entry`` and
``audit_entry_file``, with a migration. Generate it, review it and apply it:

.. code-block:: terminal

    $ php bin/console doctrine:migrations:diff
    $ php bin/console doctrine:migrations:migrate

Without DoctrineMigrationsBundle, create the tables with the schema tool
instead:

.. code-block:: terminal

    $ php bin/console doctrine:schema:update --force

Next Steps
----------

The bundle records nothing until an entity opts in. Continue with
:doc:`auditing your first entity </auditing-entities>`. If you use the Vivace
admin, read :doc:`/admin` next.

.. _`Symfony Flex`: https://symfony.com/doc/current/setup/flex.html
