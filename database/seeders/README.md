# Reference data seeders

For outsourced staff, use the standalone `OutsourcedStaffSeeder` with its private
snapshot. See [outsourced staff deployment instructions](../../docs/outsourced-staff.md#seed-an-existing-server-from-localhost).
Personal staff data is excluded from Git and from the default database seeder.

## Contractor staff received 31 December 2026

The standalone `ContractorOutsourcedStaffSeeder` reads all eight private workbooks
from `storage/app/private/seed-data/contractor-staff/`:

- `Outsourced AWPO Staff.xlsx`
- `Outsourced Bimla Staff.xlsx`
- `Outsourced Brady Staff.xlsx`
- `Outsourced Cyclops CFA Staff.xlsx`
- `Outsourced Good Year Staff.xlsx`
- `Outsourced JMD Staff.xlsx`
- `Outsourced KORE Staff.xlsx`
- `OUTSOURCED NCES STAFF.xlsx`

After the contractor master is available, run:

```bash
./vendor/bin/sail artisan db:seed --class=ContractorOutsourcedStaffSeeder
```

On the existing Docker Compose server:

```bash
sudo docker compose exec laravel.test php artisan db:seed --class=ContractorOutsourcedStaffSeeder --force
```

The 5,218 source rows are assigned to their existing contractor records by full
contractor name or workbook agency name (for example, `AWPO`). The AWPO workbook
also accepts the existing `AWPO/Cyclops` contractor name. Employee
numbers are compared case-insensitively and Aadhaar numbers are compared after
removing spaces and hyphens, across all contractors. A match on either key skips
the row and preserves existing staff and audit history. Repeated identity pairs
within a contractor are imported once. Conflicting identity pairs are held for
review, and the source file and row numbers are reported. Eight invalid Aadhaar
values are left blank for new staff and reported. Aadhaar is encrypted by the
model, and audit records contain operational fields only. KORE's competency card
column has no corresponding staff field, so its verification status is blank.

New staff are active. All writes and audits are committed in one transaction.
An identical rerun creates no duplicate staff or audit records. Keep the source
workbooks and the private `aadhaar-conflicts-review.csv` outside Git. The review
file lists the four conflicting rows (two duplicate Aadhaar pairs) with full
Aadhaar numbers and source references. Correct the source records after review and rerun
the seeder to import any previously held staff.

## KSJ outsourced staff

Upload the private `KSJ Outsources staff details.xlsx` workbook to
`storage/app/private/seed-data/contractor-staff/` on the target server.
Run the standalone seeder after the KSJ contractor master exists:

```bash
./vendor/bin/sail artisan db:seed --class=KsjOutsourcedStaffSeeder
```

On the existing Docker Compose server:

```bash
sudo docker compose exec laravel.test php artisan db:seed --class=KsjOutsourcedStaffSeeder --force
```

The workbook contains 676 staff rows in List 15 and 532 in List 22.
List 22 takes precedence when both lists contain the same employee and
Aadhaar identity. List 15's separate 13-row supervisor reporting section
is excluded. Its competency card field does not supply police verification
status, so that status is blank for staff found only in List 15.

Verification in an empty test database created 717 staff, skipped 481 repeated
identities and held 10 conflicting rows (five shared Aadhaar numbers with
different employee IDs) for review. The invalid birth date in List 15 row 565
is left blank and reported. The seeder reports conflicting worksheet and row
references for correction. Existing staff are preserved when either identifier
matches globally, so the number created on an existing server may be lower.
An identical rerun creates no additional staff or audits. Keep the workbook
outside Git.

## Update SKM outsourced staff

Copy the supplied `outsourced-staff-import-sample.xlsx` workbook to
`storage/app/private/seed-data/skm-outsourced-staff.xlsx` on the target server.
Run the standalone seeder after the SKM contractor master exists:

```bash
./vendor/bin/sail artisan db:seed --class=SkmOutsourcedStaffSeeder
```

On a production Docker Compose deployment, use:

```bash
sudo docker compose exec laravel.test php artisan db:seed --class=SkmOutsourcedStaffSeeder --force
```

The supplied workbook contains 67 staff rows. The seeder matches staff by
employee ID, updates the supplied fields and creates missing SKM staff. Blank
permit and verification fields preserve existing values. Existing active status
is retained, and new records are active. Staff absent from the workbook are
retained. Aadhaar formatting is normalized before the model encrypts it.
Conflicting employee IDs belonging to another contractor abort the transaction.
The seeder reports created, updated and unchanged counts, and reruns with the
same data do not create duplicate audits. The workbook contains personal data
and should be transferred privately, independently of Git.

For historical SDMs, use the standalone `HistoricalSdmSeeder` after the contractor,
station and staff masters are in place. Upload its private manifest and the original
JMD and NCES workbooks separately. See [historical data server upload](../../docs/historical-sdm-import.md#seed-the-historical-data-on-an-existing-server)
for the files and server command. This seeder is excluded from `DatabaseSeeder`;
reruns skip an identical import without changing existing records or audits.

## Historical employee data received 31 December 2026

The standalone `HistoricalEmployeeDataSeeder` imports the eight agency workbooks
into the existing historical SDM tables. Upload these private files from
`storage/app/private/seed-data/` to the same directory on the destination:

- `historical-employee-data.json`
- `Bimla Data.xlsx`
- `SKM Data.xlsx`
- `KORE Data.xlsx`
- `Cyclops CFA DATA.xlsx`
- `GYSS Data.xlsx`
- `NCES Data.xlsx`
- `JMD Data.xlsx`
- `KSJ Data.xlsx`

The manifest records the contractor, selected worksheet, source checksum and
historical row count for each file. The consolidated NCES worksheet includes the
incidents in its four secondary worksheets (1,613 rows). Twelve of the extracts
have differences from the consolidated incident values, so the consolidated
worksheet is used as the source of record. The JMD `AUTH` worksheet is staff
reference data. Serial-number-only rows are ignored.

Run after the contractor, station and outsourced staff masters are available:

```bash
./vendor/bin/sail artisan db:seed --class=HistoricalEmployeeDataSeeder
```

On the existing Docker Compose server:

```bash
sudo docker compose exec laravel.test php artisan db:seed --class=HistoricalEmployeeDataSeeder --force
```

Every imported historical field is compared within the contractor, including
date, memo, line, station, employee name and ID, Aadhaar, discrepancy, action,
penalty, C&P and negative points. Date formats, whitespace, text case and numeric
precision are normalized for comparison. Workbook serial numbers and secondary
reference columns are available in the original files as source metadata. The
seeder skips matching incidents already in history or earlier in the bundle and
retains records with differing historical values. Repeated runs skip the same
source import, and existing history and audit records are preserved.

The manifest and workbooks contain private source data and are excluded from Git.
The bundle contains 21,720 historical rows after excluding 93 serial-only rows.
Verification against the earlier 16,490-row JMD/NCES imports created 5,240
additional rows and skipped 16,480 matches. An identical second run added no
history or audits.

`LineSeeder` recreates all 16 existing lines. `StationSeeder` recreates all 289
stations and automatically creates missing lines. Both use the real database
snapshot in `data/locations.json` from 31 October 2026.

Run either independently in Sail:

```bash
./vendor/bin/sail artisan db:seed --class=LineSeeder
./vendor/bin/sail artisan db:seed --class=StationSeeder
```

From Windows PowerShell:

```powershell
docker compose exec laravel.test php artisan db:seed --class=LineSeeder
docker compose exec laravel.test php artisan db:seed --class=StationSeeder
```

Station data preserves the source reference fields, sequence numbers, active
status, and separate records for interchange stations. Line colors follow the
existing model's color palette. Existing lines and stations are reused by their
application codes and are never overwritten. Reruns create no duplicate records
or audit entries. A station already assigned to a different line causes the
station seeder to roll back its writes, including any newly created lines.

`DatabaseSeeder` runs lines, stations, then contracts after the existing role,
designation, and administrator seeders. Only the default database seeder needs
the configured administrator credentials.

## Real contract seed data

`ServiceContractSeeder` recreates the latest versions of the 10 real contracts
in the local database as of 31 October 2026. It includes their 10 contractors,
coverage mappings and 126 saved penalty clauses. Its location dependencies use
the shared snapshot of all 16 lines and 289 stations.
The original source document is `Contract Details_As on 01.10.2026.xlsx`;
the snapshot includes subsequent coverage and contract edits saved in the app.

Run it independently in Sail:

```bash
./vendor/bin/sail artisan db:seed --class=ServiceContractSeeder
```

From Windows PowerShell, use the same Sail application container:

```powershell
docker compose exec laravel.test php artisan db:seed --class=ServiceContractSeeder
```

The checked-in `data/service-contracts.json` snapshot preserves contract groups,
version numbers, effective dates, publication timestamps, and current statuses
(8 published, 2 draft). Superseded versions and demo contracts are excluded.
The BHS contract has no penalty clauses in the source database.

Database IDs are resolved using line and station codes and contractor names.
The station `station_id` field is the existing source-system station identifier,
not a database foreign key. User assignments, user IDs, document attachments,
and previous audit history are excluded.

Rerunning the seeder leaves existing master records and any existing version of
the same contractor/service/contract reference unchanged. It preserves local
edits, coverage, and penalties. Conflicting station-to-line mappings cause the
standalone contract seeder to roll back. Each seeder creates its new records and
audit entries in the same transaction with no user actor.

## Existing servers with different line codes

Do not delete lines or stations to make the seeders run. Use the one-time
reconciliation command before rerunning the station and contract seeders:

```bash
php artisan locations:reconcile-lines
```

In the existing Docker Compose deployment, prefix Artisan commands with
`sudo docker compose exec laravel.test`, for example:

```bash
sudo docker compose exec laravel.test php artisan locations:reconcile-lines
```

The default command is a read-only preview. It matches existing stations by
their application `code` to `data/locations.json`, then infers each existing
line's canonical snapshot code from all its matching stations. It never matches
lines by name: separate Blue Line records, for example, have the same name.
Review every mapping; applying it treats the snapshot station identities as
authoritative for line membership, including local stations on the mapped line.

After taking a verified database backup, run during a maintenance window with
web requests and background writers paused:

```bash
sudo docker compose exec laravel.test php artisan locations:reconcile-lines --apply
sudo docker compose exec laravel.test php artisan db:seed --class=StationSeeder --force
sudo docker compose exec laravel.test php artisan db:seed --class=ServiceContractSeeder --force
```

Stop if any command fails. Reconciliation creates missing target lines and
normalizes target line names to the snapshot labels. It updates all stations
on each mapped source line, service contracts' primary `line_id`, and contract
line coverage pivots together. Existing pivot destinations are deduplicated;
swapped source and destination codes are resolved from the original references.
New lines, name corrections, station moves, contract moves, and audit entries
commit in one transaction. Reruns make no additional changes or audit entries.

Station and contract IDs, station source-system fields, user assignments,
station coverage pivots, and historical memo snapshots are preserved. Old line
rows are retained. Lines without usable snapshot evidence are left unchanged;
unknown legacy codes are reported. A known station with no line, or a source
line whose stations imply multiple snapshot lines, aborts the entire operation.
Those cases require correcting the assignments before rerunning; the command
does not guess a mapping or silently bypass the seeder's conflict checks.

Deploy the new command, service, and updated repository files before running
these commands on an existing server. No migration is required. Avoid rerunning
the full `DatabaseSeeder` solely to resume this failure: it also resets the
administrator credentials and role assignments from the server configuration.
