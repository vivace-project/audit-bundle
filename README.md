# vivace-project/audit-bundle

Audit trail of Doctrine entity changes for Symfony, with the history in the Vivace admin.

Every create, update and delete of an entity that implements a marker interface is stored as an entry: who acted, which
record, what happened, and the whole state of the record before and after the change. Single fields can be ignored or
masked with attributes, and events of your own can be recorded by hand. With the Vivace admin, every audited record gets
its history and the admin gets an audit log of all entries.

`vivace-project/audit-bundle` is part of [Vivace](https://vivace-project.org/), a lean, independent open-source ecosystem for Symfony, built from selected Sonata components and maintained for the long term. It is not one of the core packages: it has its own repository, its own issues and its own releases.

## Requirements

PHP 8.2 or newer, Symfony 7.4 or 8.x, Doctrine ORM 2.20 or 3.3 or newer with DoctrineBundle 2.13 or newer. Symfony's
security is optional: with it, the authenticated user is recorded as the subject of an entry. The history and the audit
log in the admin need `vivace-project/admin-bundle` and `vivace-project/admin-orm-bundle`.

## Installation

```bash
composer require vivace-project/audit-bundle
```

If Symfony Flex does not register the bundle, add it to `config/bundles.php`:

```php
return [
    // ...
    Vivace\AuditBundle\VivaceAuditBundle::class => ['all' => true],
];
```

The bundle maps its two entities itself. Create their tables, `audit_entry` and `audit_entry_file`, with a Doctrine
migration (`doctrine:migrations:diff`, then `doctrine:migrations:migrate`) or with `doctrine:schema:update`.

## Example

An entity is audited as soon as it implements `Vivace\AuditBundle\Model\AuditInterface`:

```php
use Doctrine\ORM\Mapping as ORM;
use Vivace\AuditBundle\Model\AuditInterface;

#[ORM\Entity]
class Order implements AuditInterface
{
    // ...
}
```

## Documentation

Read the documentation at [docs.vivace-project.org](https://docs.vivace-project.org/audit-bundle/) or in
[`doc/`](doc/index.rst).

## Contributing and security

Issues and pull requests are welcome in this repository, see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security issues privately, see [.github/SECURITY.md](.github/SECURITY.md).

## License

Released under the MIT License, see [LICENSE](LICENSE): Copyright (c) 2026 [Byteworks GmbH](https://byteworks.ch).
