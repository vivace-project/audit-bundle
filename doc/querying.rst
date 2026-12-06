Querying the Audit Trail
========================

Two services read the entries: the repository of the entries for simple
lookups, and ``AuditHistory`` for the history of a record, which also rebuilds
the record as it was at an entry. The admin's history is built on the latter.

The Repository
--------------

``Vivace\AuditBundle\Repository\AuditEntryRepository`` is the Doctrine
repository of the entries. Besides the usual methods of a repository, it finds
the entries of an object and the newest entries, both newest first::

    use App\Entity\Order;
    use Vivace\AuditBundle\Repository\AuditEntryRepository;

    /** @var AuditEntryRepository $repository */
    $entries = $repository->findByObject(Order::class.': 42');
    $latest = $repository->findRecent(50);

``findByObject()`` compares the object of the entries exactly (see
:doc:`/entries`), so it finds the entries recorded under that class only.

The History of a Record
-----------------------

``Vivace\AuditBundle\Service\AuditHistory`` reads the history of audited
entities::

    use App\Entity\Order;
    use Vivace\AuditBundle\Service\AuditHistory;

    /** @var AuditHistory $history */
    $entries = $history->entries(Order::class, ['42']);
    $latest = $entries[0];

    $author = $history->author($latest);  // the user, else the command, else the IP address
    $state = $history->stateAt($latest);  // every field of the record right after the entry
    $order = $history->objectAt($latest); // the record as it was then

``entries()`` takes the class and the values of the identifier (one per field
of a composite identifier) and returns the entries of the record, newest first,
also those recorded under a subclass. ``entriesOfClass()`` returns the entries
of all records of a class, newest first, a page at a time
(``entriesOfClass(Order::class, 20, 40)``), and ``entry()`` one entry by its
identifier.

The State at an Entry
~~~~~~~~~~~~~~~~~~~~~

``stateAt()`` returns the state of the record right after the entry, as an array
like the state an entry stores; for a delete, the state right before it. It
merges the entries of the record up to the given one.

``diff()`` compares the states at two entries of the same record, field by
field::

    foreach ($history->diff($older, $newer) as $field => $change) {
        // $change['old'], $change['new'], $change['same']
    }

``changes()`` lists the fields of one entry with their values before and after
in a readable form, as the audit log of the admin shows them: a relation as the
text of the related record, loaded when the entry has no label, or as
``Customer #17`` when the record no longer exists.

The Record as It Was Then
~~~~~~~~~~~~~~~~~~~~~~~~~

``objectAt()`` returns a new object of the entity with the state at the entry,
an object that Doctrine does not manage. Use it to show or compare an old
version, never to save it.

* Fields get their values through the Doctrine type of their column, enums by
  their value.
* Relations are loaded from the references of the state, so a related record
  shows its current state, not the one it had then. A related record deleted
  since stays empty.
* What cannot be restored, such as a value of an unknown type, a masked value
  that does not fit its field, or a relation of an older entry that holds only a
  text, keeps the current value of the record, or stays empty.

``objectAt()`` also works for a record that no longer exists, from the entries
recorded before its delete. It returns ``null`` for an entry whose object is not
an entity, such as an event recorded by hand without a record.
