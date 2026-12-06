Subjects and Context
====================

Every entry records who acted, its subject, and may carry a context of
additional data. Both are arrays that the entry stores as JSON.

Who Acted
---------

The bundle resolves the subject when the entry is written:

* in an HTTP request, the user identifier of the logged-in user (with Symfony's
  security), the IP address and the user agent:
  ``{"user": "anna", "ip": "203.0.113.7", "browser": "Mozilla/5.0 ..."}``;
* in a console command, the name of the command:
  ``{"command": "app:import-orders"}``;
* a subject you set yourself always wins, see below.

The IP address comes from Symfony's ``Request::getClientIp()``. Behind a reverse
proxy or a load balancer, configure Symfony's trusted proxies, or every entry
records the address of the proxy.

.. note::

    The IP address and the user agent of every request that changes an audited
    entity end up in the audit trail. Take this into account when you decide how
    long to keep the entries (see :doc:`/archiving`).

Naming the Subject Yourself
---------------------------

To record a subject of your own, for example a system actor or the user on
whose behalf a job runs, set it on the subject provider before the flush. Inject
``Vivace\AuditBundle\Subject\RequestAuditSubjectProvider`` and call
``setSubject()`` with an object that implements
``Vivace\AuditBundle\Model\AuditSubjectInterface``::

    // src/Audit/SystemSubject.php
    namespace App\Audit;

    use Vivace\AuditBundle\Model\AuditSubjectInterface;

    final class SystemSubject implements AuditSubjectInterface
    {
        public function __construct(private readonly string $name)
        {
        }

        public function toArray(): array
        {
            return ['user' => $this->name];
        }
    }

::

    // src/MessageHandler/SyncPricesHandler.php
    namespace App\MessageHandler;

    use App\Audit\SystemSubject;
    use App\Message\SyncPrices;
    use Symfony\Component\Messenger\Attribute\AsMessageHandler;
    use Vivace\AuditBundle\Subject\RequestAuditSubjectProvider;

    #[AsMessageHandler]
    final class SyncPricesHandler
    {
        public function __construct(
            private readonly RequestAuditSubjectProvider $subjects,
            // ...
        ) {
        }

        public function __invoke(SyncPrices $message): void
        {
            $previous = $this->subjects->getSubject();
            $this->subjects->setSubject(new SystemSubject('price-sync'));

            try {
                // ... change and flush the entities
            } finally {
                $this->subjects->setSubject($previous);
            }
        }
    }

``toArray()`` gives what the entry stores. Use the keys ``user``, ``command`` or
``ip`` for the name of the actor: the history of the admin shows the first of
them that is set as the author of a revision.

The subject you set is reset at the end of each HTTP request and each console
command, so it does not leak into the next request of a long-running process. A
Messenger worker runs as one console command, though: a subject that a message
handler sets stays for the messages the worker handles after it. That is why the
handler above restores the previous subject when it is done.

Recording an HTTP Header
------------------------

A controller can copy an HTTP header into the context of the entries of its
requests with the attribute ``Vivace\AuditBundle\Attribute\AuditContextHeader``::

    // src/Controller/OrderController.php
    namespace App\Controller;

    use Symfony\Component\HttpFoundation\Response;
    use Vivace\AuditBundle\Attribute\AuditContextHeader;

    final class OrderController
    {
        #[AuditContextHeader(header: 'x-audit-context', as: 'onBehalfOf')]
        public function update(): Response
        {
            // ...
        }
    }

The value is trimmed, cut to 255 characters and stored under
``context[onBehalfOf]``; without ``as``, under the name of the header. A header
that is missing or empty is not recorded. The attribute works on a method or on
the controller class, and you can repeat it for several headers.

The header comes from the client, so the bundle keeps it apart from the
authenticated subject: treat it as what the client claims, not as a fact.

Adding Context of Your Own
--------------------------

The bundle takes the context from the request attribute ``_audit_context`` of
the current request, an array with string keys. Any code that runs before the
flush can add to it::

    // src/Controller/OrderController.php
    $context = $request->attributes->get('_audit_context', []);
    $request->attributes->set('_audit_context', [...$context, 'ticket' => 'SUP-1234']);

Merge with what is there, as above: ``#[AuditContextHeader]`` writes the same
attribute before the controller runs. Outside an HTTP request, entries have no
context, unless you :doc:`record them yourself </recording-events>`.
