Auditing Entities
=================

The bundle records the changes of the entities that opt in. There is no list of
entities in the configuration: an entity opts in in its own class.

Opting an Entity In
-------------------

An entity is audited as soon as it implements the marker interface
``Vivace\AuditBundle\Model\AuditInterface``. The interface has no methods::

    // src/Entity/Order.php
    namespace App\Entity;

    use Doctrine\ORM\Mapping as ORM;
    use Vivace\AuditBundle\Model\AuditInterface;

    #[ORM\Entity]
    class Order implements AuditInterface
    {
        // ...
    }

The subclasses of an audited entity are audited as well, and so are Doctrine
proxies of it: an entry always names the class of the entity itself.

What Is Recorded
----------------

Every create, update and delete of an audited entity is recorded as an entry
(``Vivace\AuditBundle\Entity\AuditEntry``), in web requests, console commands
and message handlers alike. An entry holds who acted, which record, the action
(``create``, ``update`` or ``delete``) and the whole state of the record before
and after the change. :doc:`/entries` describes what an entry stores.

One flush gives one entry per entity, however many of its fields and
collections changed. Saving a form once gives one entry, and so one revision in
the history of the admin.

A flush that changes nothing of an audited entity records nothing, and neither
does a change of only fields marked with ``#[AuditIgnore]`` (see
:doc:`/ignoring-and-masking`).

Relations and Collections
-------------------------

Changes of relations are part of the entry of the entity that holds them:

* a to-one relation (``ManyToOne``, ``OneToOne``) that is set, changed or
  cleared;
* a collection (``OneToMany``, ``ManyToMany``) whose elements were added or
  removed, that was emptied with ``clear()`` or that was replaced by another
  collection.

A collection replaced by one with the same elements is no change, and neither is
one that was cleared and filled again with the elements it had. The state of
the record holds every relation as a reference to the related record, not as a
copy of it; the related record's own changes are in its own entries, if it is
audited.

Each side of a bidirectional relation is recorded in the entry of the entity
that holds it, as far as your code changed it. For example, a method
``Article::addComment()`` that adds a new comment to the collection of the
article and sets the article of the comment records an update of the article
(its comments) and the create of the comment (with its article). Code that only
sets the article of the comment leaves the collection of the article unchanged,
and so records nothing for the article.

.. tip::

    Recording never loads a relation. An entry holds the identifier of a related
    record that is not loaded, and the stored elements of collections that are
    not loaded come from one query per collection field for all entities of a
    flush.

When Entries Are Written
------------------------

Entries are written by a Doctrine listener of the bundle, in the flush that
changes the entities, as part of its transaction: a flush that fails or whose
transaction is rolled back leaves no entry behind. Updates and deletes join the
flush; the entry of a create is written right after the insert of its record.

An entry that refers to a record the same flush inserts, and that has no
identifier yet when the entry is written, gets the identifier of that record
right after the flush.

.. _auditing-decimals:

Decimal Columns
---------------

Doctrine compares the values of decimal columns as strings. A database that
returns them without trailing zeros, as SQLite returns ``249`` for ``249.00``,
turns saving a form that leaves a decimal alone into a change, and the entry
records ``249`` → ``249.00``.

With the option ``ignore_decimal_notation``, a decimal whose old and new value
are the same number is no change, and an entry about other fields shows it
unchanged:

.. code-block:: yaml

    # config/packages/vivace_audit.yaml
    vivace_audit:
        ignore_decimal_notation: true

The values are compared as numbers written as text, never as floats, so no
precision is lost. The option is off by default, so that an entry records what
Doctrine writes.
