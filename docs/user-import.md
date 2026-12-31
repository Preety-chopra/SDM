# User workbook import

`users:import` reads the first worksheet of an XLSX file with these four columns, in order:

| Name | Role | Employee Number | Designation |
| --- | --- | --- | --- |
| Example User | Station Controller | 1234 | Sr. CRA |

Names have all `*` marks removed and whitespace collapsed. The example becomes
`Example User 1234`. Employee numbers must contain digits only. Leading zeros in
text cells are preserved, including in usernames and passwords. Excel numeric
display formatting is not applied; store zero-padded employee numbers as text.

New users are enabled, have no email or station assignment, and receive the
requested initial password format `Dmrc@<employee number>`. The existing User
model hashes it before storage. Passwords and hashes are never printed or
included in audit records. This command does not introduce a forced password
change on first login; users can change their passwords through the existing flow.

## Roles and designations

| Workbook role | Existing application role |
| --- | --- |
| DGM/CMC | `deputy_general_manager` |
| Line Manager | `assistant_manager` |
| Station Controller | `station_controller` |
| Station Manager | `station_manager` |

Role labels ignore case and repeated whitespace. All referenced roles must
already exist under the `web` guard. The command does not create roles or change
their permissions. Station Controllers use `station_controller`.

Designations match existing codes or names, ignoring case, spaces, periods and
slashes. `Manager` maps to `MGR`; `Sr CRA` and `Sr.CRA` map to `Sr. CRA`;
`Head CRA` and `Hd CRA` map to `Hd. CRA`; `Sr. Head CRA` maps to `Sr. Hd. CRA`;
`Sr SC/TO` maps to `Sr. SC/TO`. Missing designations are created as active master
records, using the normalized code as their name. Inactive matches are rejected;
they are never silently reactivated. Ambiguous master matches must be resolved
before import. Other designation meanings, such as SC/TO and SM/LS, are retained.

## Run

Place the workbook in `storage/app/private/imports/`. This directory is ignored by
Git. Supply the ID of an enabled actor with both `users.create` and `roles.manage`
permissions for authorization and audit attribution.

Validate first:

```bash
./vendor/bin/sail artisan users:import storage/app/private/imports/users-2026-12-31.xlsx --actor=1 --dry-run
```

Create the accounts by omitting `--dry-run`:

```bash
./vendor/bin/sail artisan users:import storage/app/private/imports/users-2026-12-31.xlsx --actor=1
```

When running from Windows PowerShell without a WSL distribution for Sail, use the
existing Sail container through Docker Compose:

```powershell
docker compose run --rm --no-deps -T laravel.test php artisan users:import storage/app/private/imports/users-2026-12-31.xlsx --actor=1 --dry-run
```

Omit `--dry-run` from that command to create accounts. MySQL and the configured
cache service must already be running when using `--no-deps`.

The dry run validates every row and reports new users, skipped employee numbers,
and new designations without writing users, designations, role links or audit
records. Existing employee numbers are skipped, preserving names, passwords,
roles, designations and enabled status. This also means an existing account with
a different role is not reassigned by the importer.

Duplicate employee numbers in the workbook, username collisions with another
account, invalid required values, unknown roles, formulas, boolean/error cells,
malformed workbooks and missing roles abort validation before any writes. Blank
rows are ignored. Files are limited to 10 MB and 10,000 user rows; XML parts are
limited to 20 MB and external XML entities are rejected. Employee numbers are
limited to 67 digits to keep the requested password within bcrypt's 72-byte limit.

All new users, role links, new designations and their `user.created` and
`designation.created` audits are committed in one transaction. A write or audit
failure rolls back the entire import. Database uniqueness constraints remain the
final protection against concurrent inserts.

## Verified workbook dry run

The supplied 31 December 2026 workbook was copied to the private path above.
A local dry run with actor 1 reported **1,981 new users**, **1 existing employee
number skipped**, and **7 new designations**. These counts reflect the current
local database and can differ on another server. The dry run did not create any
accounts or change the existing account.
