Archiving Entries
=================

An audit table only grows. The command ``vivace:audit:archive`` exports the
entries older than a cutoff to a file and then deletes them from the database.

Exporting and Deleting Old Entries
----------------------------------

.. code-block:: terminal

    $ php bin/console vivace:audit:archive --before="1 year ago" --output=var/audit-archive.jsonl

The command writes one entry per line as JSON (JSON Lines), with its
identifier, subject, object, action, context, the state before and after, when
it was recorded and when its event happened, and its files with their content
in Base64. It appends to an existing file, so you can archive into the same file
again and again.

It only ever deletes entries that were written to the export first. It works in
batches: each batch is written to the file and flushed to the disk before its
entries are deleted. If writing fails, the command stops before it deletes the
entries of that batch, and says how many entries it archived until then.

The options:

``--before``
    The cutoff: entries recorded before it are archived. Any date or relative
    time PHP understands, such as ``"6 months ago"`` or ``"2026-01-01"``. The
    default is ``"1 year ago"``.

``--output`` (``-o``)
    The file to write to. Required, unless ``--dry-run`` is given.

``--batch``
    The number of entries exported and deleted per batch, 500 by default.

``--dry-run``
    Only counts the entries that would be archived; writes and deletes nothing.

To see how many entries a cutoff would archive:

.. code-block:: terminal

    $ php bin/console vivace:audit:archive --before="6 months ago" --dry-run

The cutoff applies to the time an entry was recorded (``created_at``), not to
the time of its event.

Archived Entries and the History
--------------------------------

Archived entries are gone from the database, so the history of a record in the
admin starts with its oldest remaining entry. Each entry holds the whole state
of its record, so the remaining revisions stay complete.

.. tip::

    Run the command regularly, for example from a cron job or a scheduled task,
    and keep the export files as long as your retention rules require.
