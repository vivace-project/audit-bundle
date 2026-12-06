Recording Events Explicitly
===========================

Besides the changes of entities, you can record events of your own, such as an
export, a login as another user or an import from another system. Inject
``Vivace\AuditBundle\Service\AuditService`` and record the event with one of its
methods.

Recording an Event
------------------

``recordAndFlush()`` records an entry through Doctrine's unit of work and
flushes the entity manager::

    // src/Controller/ExportController.php
    namespace App\Controller;

    use App\Entity\Order;
    use Symfony\Component\HttpFoundation\Response;
    use Vivace\AuditBundle\Service\AuditService;
    use Vivace\AuditBundle\Subject\AuditSubjectProviderInterface;

    final class ExportController
    {
        public function __construct(
            private readonly AuditService $auditService,
            private readonly AuditSubjectProviderInterface $subjects,
        ) {
        }

        public function export(Order $order): Response
        {
            $this->auditService->recordAndFlush($this->subjects->getSubject(), Order::class.': '.$order->getId(), 'export');

            // ...
        }
    }

The arguments are the subject (see :doc:`/subjects-and-context`), the object
(``<class>: <identifier>`` for a record, any text or ``null`` otherwise) and
the action. ``AuditSubjectProviderInterface::getSubject()`` gives the subject the
bundle would record for a change at this moment.

The action is any text, or a case of ``Vivace\AuditBundle\Model\AuditAction``.
The bundle uses ``create``, ``update`` and ``delete`` for the changes it records
itself; give your events actions of their own, so that they are easy to find.

``record()`` takes the same arguments, but does not flush: the entry is written
with the next flush of the entity manager, together with your other changes.

Recording Without a Flush
-------------------------

``recordIsolated()`` inserts the entry at once through DBAL, outside the unit of
work::

    $this->auditService->recordIsolated($subject, Order::class.': 42', 'export');

The entry needs no flush, and a later flush neither includes it nor loses it.
This suits code that must not flush the entity manager, and events that must be
written whether or not a later flush succeeds. ``recordIsolated()`` shares the
connection of the ORM, so a transaction around your code still wraps it: a
rollback removes the entry as well.

Context, States and the Time of the Event
-----------------------------------------

All three methods also take a context, the state before and after, and when the
event happened, if that was earlier than now::

    $this->auditService->recordIsolated(
        $subject,
        Order::class.': 42',
        'import',
        ['source' => 'erp'],
        dataNew: ['status' => 'shipped'],
        originatedAt: $importedAt,
    );

The signature of all three is ``(AuditSubjectInterface $subject, ?string
$object, AuditAction|string $action, array $context = [], array $dataOld = [],
array $dataNew = [], ?\DateTimeImmutable $originatedAt = null)``, and each
returns the ``AuditEntry``. The entry records its own time
(``getCreatedAt()``); ``originatedAt`` is the time of the event, for example
when an imported change happened in the other system. The admin's audit log
shows both.

Attaching a File
----------------

``addFile()`` attaches a file to an entry that is not flushed yet, for example
the document an export produced. The file is written together with the entry,
with its path, its MIME type and its content::

    use Symfony\Component\HttpFoundation\File\File;

    $entry = $this->auditService->record($subject, Order::class.': 42', 'export');
    $this->auditService->addFile($entry, new File('/var/exports/order-42.pdf'));
    $this->entityManager->flush();

The content is stored in the database, in the table ``audit_entry_file``, and
removed together with its entry. Attach files to entries of ``record()``, not of
``recordIsolated()``, whose entries are already written.
