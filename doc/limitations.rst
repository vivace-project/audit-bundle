Limitations
===========

Clearing a Collection With ``clear()``
--------------------------------------

``Collection::clear()`` resets the snapshot Doctrine keeps of a collection, so
at the time of the flush the removed elements are no longer known:

* a collection that is only cleared records nothing;
* a collection that is cleared and filled again records its new elements, but
  the state before lacks the removed ones.

Replace the collection instead, or remove its elements one by one::

    // instead of $order->getTags()->clear()
    $order->setTags(new ArrayCollection([$express]));

Only Changes Through the Unit of Work
-------------------------------------

The bundle records what Doctrine's unit of work writes when you flush. Changes
that bypass it are not recorded: DQL ``UPDATE`` and ``DELETE`` queries, queries
through DBAL and SQL that other programs run. Record such changes yourself if
they matter, see :doc:`/recording-events`.

Creates Are Written After Their Flush
-------------------------------------

The entry of a create is written right after the flush that inserted the entity,
with one more flush (see :doc:`/auditing-entities`). Without a transaction
around both, a failure between the two flushes leaves the entity without its
create entry. Updates and deletes are written in the flush of the change.

Attributes on Inherited Private Properties
------------------------------------------

``#[AuditIgnore]`` and ``#[AuditMask]`` have no effect on a private property of
a parent class of the audited entity, see :doc:`/ignoring-and-masking`.

The Default Entity Manager
--------------------------

The bundle maps its entries in the default entity manager and writes them
through it. Keep the audited entities in the default entity manager as well.

Labels of Related Records
-------------------------

A reference to a related record has its text (``label``) only if the record was
loaded when the entry was written. The audit log shows the stored text where
there is one; otherwise it loads the related record and shows its current text,
or its class and identifier when it no longer exists. The revisions in the
history of a record show related records as they are now, see
:doc:`/querying`.
