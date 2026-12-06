Configuration Reference
=======================

The bundle works without any configuration: which entities are audited, and how
their fields are treated, is set in the entity classes. These are all its
options with their defaults:

.. code-block:: yaml

    # config/packages/vivace_audit.yaml
    vivace_audit:
        # Whether the Vivace admin shows the audit log of all entries (needs
        # vivace-project/admin-orm-bundle). The history of the records does not
        # depend on it.
        admin: true

        # Whether a decimal that only changes its notation ("10.5" to "10.50") is
        # no change.
        ignore_decimal_notation: false

The options in detail:

``admin``
    See :doc:`/admin`.

``ignore_decimal_notation``
    See :ref:`auditing-decimals`.
