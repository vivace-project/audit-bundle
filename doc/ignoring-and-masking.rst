Ignoring and Masking Fields
===========================

Two attributes on the properties of an audited entity set how single fields are
treated. There is no configuration for them, the entity class says it::

    // src/Entity/Customer.php
    namespace App\Entity;

    use Doctrine\ORM\Mapping as ORM;
    use Vivace\AuditBundle\Attribute\AuditIgnore;
    use Vivace\AuditBundle\Attribute\AuditMask;
    use Vivace\AuditBundle\Model\AuditInterface;

    #[ORM\Entity]
    class Customer implements AuditInterface
    {
        // ...

        #[ORM\Column(nullable: true)]
        #[AuditIgnore]
        private ?\DateTimeImmutable $lastLoginAt = null;

        #[ORM\Column(nullable: true)]
        #[AuditMask]
        private ?string $iban = null;
    }

Ignoring a Field
----------------

``#[AuditIgnore]`` keeps a field out of change detection. A change of only
ignored fields creates no entry, which suits housekeeping columns such as the
time of the last login or a counter of views.

When another field changes, the entry still records the value of the ignored
field, before and after: an entry always holds the whole state of the record.

Masking a Field
---------------

``#[AuditMask]`` keeps the value of a field out of the audit trail. The entry
stores ``***`` instead of the value, before and after the change, and the real
value is never read. That the field changed is still recorded, because change
detection works on the values of the entity, not on what the entry stores.

Use it for secrets and personal data that the audit trail must not hold, such as
tokens, password hashes or bank account numbers. It works on relations as well:
a masked relation is stored as ``***`` instead of its references.

.. caution::

    The bundle reads the attributes from the properties of the audited class,
    including the public and protected properties it inherits. On a private
    property of a parent class, for example of a mapped superclass, it does not
    see them, and the value of such a field is recorded as it is. Declare masked
    and ignored properties in the audited class itself, or make them protected.
