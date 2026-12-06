What an Entry Stores
====================

Each recorded change or event is an entry, an object of the class
``Vivace\AuditBundle\Entity\AuditEntry``. This page describes its parts and the
tables they are stored in.

The Parts of an Entry
---------------------

``getObject()``
    The record, as ``<class>: <identifier>``, for example
    ``App\Entity\Order: 42``. The class is the class of the entity itself, also
    when Doctrine handed you a proxy of it. A composite identifier lists its
    values separated by a comma and a space (``App\Entity\Price: 7, CHF``). An
    entry recorded by hand may name any object, or none.

``getAction()``
    What happened: ``create``, ``update`` or ``delete`` for the entries the
    bundle records itself (the cases of the enum
    ``Vivace\AuditBundle\Model\AuditAction``). An entry recorded by hand may use
    any other action, such as ``export``.

``getSubject()``
    Who acted, as an array: the user, the IP address and the user agent of an
    HTTP request, or the name of a console command. See
    :doc:`/subjects-and-context`.

``getContext()``
    Additional data, for example the value of an HTTP header. Empty unless your
    application adds some, see :doc:`/subjects-and-context`.

``getDataOld()`` and ``getDataNew()``
    The state of the record before and after the change, see below. A create has
    no state before and a delete no state after.

``getCreatedAt()``
    When the entry was recorded.

``getOriginatedAt()``
    When the event happened, for an entry recorded by hand later than its event;
    ``null`` otherwise. See :doc:`/recording-events`.

``getFiles()``
    Files attached to the entry, see :doc:`/recording-events`.

An entry never changes once it is written: it has no setters, and Doctrine
treats it as read-only, so a change to a loaded entry is never written back.
Entries are only added, or removed as a whole when you
:doc:`archive them </archiving>`.

The State Before and After
--------------------------

The state of a record holds every field of the entity and every relation:

.. code-block:: json

    {
        "number": "10482",
        "status": "shipped",
        "orderedAt": "2026-11-30T14:05:00.000+01:00",
        "customer": {"id": 17, "label": "Muster AG"},
        "items": [{"id": 51}, {"id": 52, "label": "2 x M8"}]
    }

Fields are stored as JSON values:

* dates and times in the format ``2026-11-30T14:05:00.000+01:00``;
* a backed enum by its value, as Doctrine stores it, another enum by the name
  of its case;
* a date interval in the format of Doctrine's ``dateinterval`` type;
* an object that implements ``JsonSerializable`` by what it serializes to,
  another object with ``__toString()`` by its text, and any other object by the
  name of its class;
* the value of a field with ``#[AuditMask]`` as ``***`` (see
  :doc:`/ignoring-and-masking`).

A relation is a reference to the related record, and a collection a list of such
references, in which:

``id``
    is the identifier of the related record. Its own changes are in its own
    entries.

``label``
    is the text of the related record (its ``__toString()``), if it was loaded at
    the time. Recording never loads a relation, so a reference to a record that
    was not loaded has only its identifier.

``class``
    is the class of the related record, only when it differs from the class the
    relation is mapped to (with inheritance).

Every entry holds the whole state, also an entry about a single changed
collection, so each entry on its own shows the record as it was.

The Tables
----------

The bundle maps its entities with PHP attributes in the default entity manager.
Your application creates the tables (see :doc:`/index`):

``audit_entry``
    The entries: ``id``, ``subject``, ``object``, ``action``, ``context``, the
    state before and after (``dataOld`` and ``dataNew``, JSON), ``created_at``
    and ``originated_at``. ``subject`` and ``context`` are JSON as well. The table
    has indexes on ``object`` and ``created_at``, the columns most lookups use.

``audit_entry_file``
    The files attached to an entry: ``path``, ``type`` (the MIME type),
    ``content`` (a blob), ``created_at`` and ``originated_at``, with the entry
    they belong to. They are removed together with their entry.

The columns of the state before and after are named by the naming strategy of
your Doctrine configuration: ``data_old`` and ``data_new`` with the underscore
strategy of Symfony's Doctrine recipe, ``dataOld`` and ``dataNew`` with
Doctrine's default strategy.
