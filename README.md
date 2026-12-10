# hkm-plugin-hospital-platform

**Solves:** `hospital.platform` · **Kernel:** `^1.22.0`

The control plane of the hospital cloud. One hospital is one tenant, with its
own database and its own host. This plugin exists so that bringing a hospital
onto the cloud is one reviewed action — a command at a terminal, or a form
behind a platform-admin session — instead of four hand-written `INSERT`s into a
registry that nothing validates.

It is the companion to [`hkm-plugin-hospital`](https://github.com/AlfaCode-Team/hkm-plugin-hospital),
which solves `hospital.operations`: the clinical system that runs *inside* one
hospital. This plugin never touches a clinical table. That plugin never learns
there is more than one hospital.

## What it owns, and what it only reads

| Tables | Owner | This plugin |
|---|---|---|
| `tenants`, `tenant_hosts` | the Tenancy plugin | reads and provisions into |
| the clinical tables | the Hospital plugin's tenant template | reads schema state only |
| `platform_sessions` | **this plugin** | reads and writes |

`platform_sessions` is deliberately separate from the Auth plugin's
`auth_sessions`: the right to provision across the whole fleet is not the same
grant as one hospital's staff login, so the two session stores never share a
row, a cookie or a lifetime.

**The `platform_sessions` migration currently lives in the consuming project,
not in this repository.** That is a known coupling, not a design: the table was
created there before the control plane was extracted into a plugin, and moving
migration ownership of an already-applied migration is a `hkm plugins upgrade`
split-reconciliation, not a file move. A second consumer of this plugin would
need that migration copied across.

## Published contracts

Four, kept narrow on purpose — the read-only directory is separate from
provisioning, and both are separate from anything that opens a hospital's own
database.

```php
HospitalDirectoryContract     all(): array
                              bySlug(string $slug): ?Hospital
                              summary(): array

HospitalProvisioningContract  provision(string $name, string $slug, array $connection): array
                              registerHost(string $tenantId, string $hostname): void

HospitalSchemaContract        states(): array
                              stateFor(string $tenantId): SchemaState
                              migrate(string $tenantId): int

PlatformAuthContract          signIn(string $email, string $password, string $ip, string $userAgent): ?string
                              authenticate(string $token): ?PlatformAdmin
                              byUserId(string $userId): ?PlatformAdmin
                              operators(): array
                              signOut(string $token): void
```

Every method on `HospitalSchemaContract` opens a hospital's own database. That
is why it is its own contract and not three methods on the directory: a caller
that only wants a list of names should not be able to reach a tenant
connection by accident.

## Commands

| Command | What it does |
|---|---|
| `hospital:add --name=… --slug=…` | registers a hospital, creates its database and migrates the tenant schema into it |
| `hospital:open --slug=… --branch=… --branch-code=…` | gives a provisioned hospital its first branch and its owner account |
| `hospital:list` | every hospital on this cloud, and whether it can be reached |
| `hospital:staff:add --slug=… --username=…` | one staff account, from a terminal |
| `platform:admin:add --email=…` | an operator for the control plane |

`hospital:add` and `hospital:open` are two steps rather than one because
`hospital:add` leaves a database whose tables are all empty, and nothing can be
done with it yet; splitting them means `add` is safe for automation while `open`,
which mints the first credential, stays a human action. `hospital:open` refuses
to run on a hospital that already has users.

## Wiring

```json
"requires": ["database.management", "tenancy.routing", "audit.trail"]
```

`audit.trail` is required for a reason worth recording: Tenancy's
`TenantHostService` depends on `AuditServiceContract` while Tenancy's own
manifest does not declare `audit.trail`. Its CLI commands get away with that by
registering the Audit provider into a scoped container by hand; on an HTTP
request there is no such hand, and resolving the host service without this line
fails with *"No binding found for AuditServiceContract in scope [kernel]"*.

Three commands register as class strings — they resolve through the
`CoreContainer`, whose `DatabasePort` is the central connection, which is the
only thing they touch. The two that reach *into* a hospital
(`hospital:open`, `hospital:staff:add`) need Tenancy's connection resolver,
which is a module-scoped binding the `CoreContainer` cannot autowire, so they
are built from a scoped container inside a `$cli->defer()` — deferred so an
HTTP request never constructs a resolver it will not use.

Commands are declared in both `module.json` and `Provider::boot()`. That is not
redundant: `DeclaredCommands` skips any entry whose constructor takes a
parameter, optional ones included, so a command with dependencies stays
`boot()`'s job — while the manifest is what `hkm plugins` and the command
inventory read.

### Config

| Key | Default | Meaning |
|---|---|---|
| `HOSPITAL_TENANT_PATH` | `database/tenants` | where a SQLite hospital's database file is created, relative to the project root. Ignored on every other driver, where the database must already exist. |

## Install

```sh
hkm plugins install hospital-platform
```

## Licence

MIT. See [LICENSE](LICENSE).
