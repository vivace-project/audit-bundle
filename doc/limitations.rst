Limitations
===========

Only Changes Through the Unit of Work
-------------------------------------

The bundle records what Doctrine's unit of work writes when you flush. Changes
that bypass it are not recorded: DQL ``UPDATE`` and ``DELETE`` queries, queries
through DBAL and SQL that other programs run. Record such changes yourself if
they matter, see :doc:`/recording-events`.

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
