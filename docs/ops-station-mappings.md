# Local OPS station name mappings

The existing OPS token's `station` claim contains its **full station name**. No
new token fields, OPS changes, or local station renaming are required.

SDM resolves that name through `ops_station_mappings`. Runtime normalization only
trims surrounding whitespace, collapses whitespace, and uppercases text. It keeps
punctuation and line suffixes. There is no fuzzy matching or fallback to a local
station name/code. Unknown names, entries awaiting review, and inactive targets
cannot establish a new SSO session. Existing SDM permissions still apply.

## Verify Kashmere Gate

Sign in through OPS using the full station name **KASHMERE GATE**. Open Create
SDM. The station stays fixed. Choose **Line 1 · Red Line** or **Line 2 · Yellow
Line** in **Line of incident**. Each new SDM starts with a blank choice. The
selected station record supplies the line and station for the saved memo and its
serial number. A saved draft keeps its original location.

The Line 1 code in the supplied CSV is KGR (ID 118). This development database
uses KG (ID 24). Line 2 uses KGM (CSV ID 120, local ID 44). The importer checks
the normalized full name and each approved line in the current database. It
stores the matching local IDs in `ops_station_line_choices`. The signed name
**KASHMERE GATE-6** still maps directly to Line 6.

## Prepared data

- The [complete import file](../database/data/ops-station-mappings.csv) contains
  all 264 OPS names with owner-approved targets.
- The [review worksheet](ops-station-mapping-review.csv) preserves reviewer notes
  and shows the approved status and current local target codes for each entry.
- Local MySQL has 257 single-station mappings and seven mappings with a required
  selection. There are no remaining review entries.

The six interchanges require an incident line for each new SDM. North Pitampura
requires a choice between Haiderpur Village and Uttari Pitampura-Prashant Vihar,
both on Line 8. Its dropdown includes both station names and codes.

Candidate IDs and codes in the worksheet refer to the supplied station CSV.
Approved targets were resolved to local records through the shared station master
reference ID and checked against their active line. The import file contains the
current local codes. Names, primary IDs, codes and active status in the station
table were preserved.

The files were derived from `operation_30122026.sql` and `stations.csv` supplied
on 31 December 2026. The SQL was parsed as text and was never executed. Its OPS
station IDs are reference metadata, not claims required from the token. CSV
`stations.id` is the local primary key; the separate CSV `station_id` column is
not an OPS identifier.

To prepare the initial file, names were compared within the OPS line after
removing formatting characters and an explicit OPS line suffix. That comparison
was used only to prepare explicit mappings; login never performs that cleanup.
The owner subsequently approved the worksheet candidates, including spelling
differences, renamed stations and interchanges. The approved local station names
are recorded with each selectable target. Login rechecks the incoming OPS name
against its alias and each target against its approved local name and active line.

Source SHA-256 checksums:

```text
operation_30122026.sql  512a6851ca2573aad874645a3d4837b1c89a01ce15d5b28a21fa16d05ef3e647
stations.csv           c1877cb9b997a03d1aee9b7a912709a2dab06063e53d53c2b4afe1bc061e8d0b
```

## Install and validate

### Production server

Use [ops-station-mappings-production.csv](../database/data/ops-station-mappings-production.csv)
on the production server if its station table matches the supplied `stations.csv`.
This file contains the 264 approved names, including all seven selectable
mappings, using the codes in that export. For example, Kashmere Gate uses
`KGR;KGM`, whereas the development file uses `KG;KGM`.

Ship the complete application release, including all new mapping migrations,
the importer, the memo form changes and this production CSV. Keep the existing
server environment, SSO keys and HTTPS configuration. In a Git deployment,
commit and push the intended changes from the development checkout before
pulling the verified release on the server.

From the existing production SDM Compose project directory, normally
`/home/administrator/SDM/SDM`, place SDM in maintenance mode and take a database
backup before updating the code:

```bash
cd /home/administrator/SDM/SDM
sudo docker compose ps
sudo docker compose exec laravel.test php artisan down
umask 077
backup_dir="$HOME/sdm-before-ops-mappings-$(date +%Y%m%d-%H%M%S)"
mkdir -p "$backup_dir"
cp .env "$backup_dir/env"
git rev-parse HEAD > "$backup_dir/revision.txt"
sudo docker compose exec -T mysql sh -c 'export MYSQL_PWD="$MYSQL_PASSWORD"; exec mysqldump --single-transaction --no-tablespaces --set-gtid-purged=OFF -u "$MYSQL_USER" "$MYSQL_DATABASE"' > "$backup_dir/sdm.sql"
test -s "$backup_dir/sdm.sql"
```

Check that the dump command succeeded. Install the intended release using the
existing deployment method, then run:

```bash
sudo docker compose exec laravel.test php artisan config:clear
sudo docker compose exec laravel.test php artisan migrate:status
sudo docker compose exec laravel.test php artisan migrate --force
sudo docker compose exec laravel.test php artisan sso:stations-import database/data/ops-station-mappings-production.csv --dry-run
```

Inspect the pending migrations before applying them. If using Git, update the
server checkout with the intended committed revision, for example with
`git pull --ff-only` on the configured deployment branch. Install Composer and
npm dependencies if their lock files changed.

The expected dry-run totals are **257 mapped, 7 with line selection, 0 require
review**. The changed count depends on which mappings already exist. If the
dry run shows a review entry, reconcile that approved target with the current
production station code before proceeding. The command can exit successfully
even when a target requires review.

After the dry-run totals match, import and verify again:

```bash
sudo docker compose exec laravel.test php artisan sso:stations-import database/data/ops-station-mappings-production.csv
sudo docker compose exec laravel.test php artisan sso:stations-import database/data/ops-station-mappings-production.csv --dry-run
sudo docker compose exec laravel.test npm run build
sudo docker compose exec laravel.test php artisan config:cache
sudo docker compose exec laravel.test php artisan route:clear
sudo docker compose exec laravel.test php artisan view:clear
sudo docker compose exec laravel.test php artisan up
```

The second dry run should also report **0 changed, 264 unchanged**.
Verify an ordinary OPS login, an interchange login with two lines, and North
Pitampura with both station names. The selected incident location must appear
on the new SDM. Ask users with earlier SSO sessions to sign in again.

The production CSV was checked against every approved candidate in the supplied
station export. An isolated Laravel importer test verified all 264 full OPS names,
14 selectable station records, the expected counts, and a no-change reimport
(272 assertions passed). The production host itself has yet to be checked.

### Development

Run inside the existing Laravel Sail environment:

```bash
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan sso:stations-import --dry-run
./vendor/bin/sail artisan sso:stations-import
```

On this Windows machine, only Docker Desktop's internal WSL distribution is
available. The equivalent commands below use the existing Sail PHP image without
publishing application ports, so they can run alongside the existing Caddy proxy:

```powershell
docker compose run --rm --no-deps laravel.test php artisan sso:stations-import --dry-run
docker compose run --rm --no-deps laravel.test php artisan sso:stations-import
```

The importer checks the selected local **code and line** against the actual
database and requires an active target. Codes are local import references only;
the token continues to send full names. Local IDs can differ from the supplied
CSV. A missing, inactive, or wrong-line target becomes a blocked review entry
labelled `Local database mismatch`; other valid mappings can still be imported.
Malformed rows or duplicate identifiers abort the entire import atomically.
Dry runs validate and report without saving mappings or audit records.

Every changed row is audited as `sso.station_mapping_imported` in the same
transaction. Reimporting an unchanged file creates no duplicate mappings or audits.
CLI imports record a null actor because they run under deployment/operator access.
No public mapping-edit endpoint is exposed.

## Review and approve

Edit the **complete import file**, retaining its header and every OPS row. The
review-only CSV is a convenient initial checklist, not a second authoritative file.

For each reviewed row:

1. Verify the incoming full OPS name and line against the proposed local station.
2. Set `station_code` to the chosen local `stations.code` and `station_line` to its
   `line_code` (for example `1`, `7`, or `AEL`, not the database `line_id`).
3. Change `status` from `review` to `mapped` and record the decision in `reason`.
4. Run the dry run and then the import again. Only changed entries receive new audits.

For example, `WELCOME-1` is explicitly mapped to `WC`, while `WELCOME-7` maps to
`WC-7`, even though both local names are `WELCOME`.

OPS combines lines in these six entries, so the current token alone cannot select
one of the corresponding local records:

| OPS ID | Full OPS name | OPS line | Local candidates |
| --- | --- | --- | --- |
| 262 | KASHMERE GATE | L-1/2 | KGR (1), KGM (2) |
| 267 | INDERLOK | L-1/5 | ILOK (1), ILOK-5 (5) |
| 290 | RAJIV CHOWK | L-2/3 | RCK (2), RCK-3 (3) |
| 332 | KIRTI NAGAR | L-3/5 | KNR-3 (3), KNR-5 (5) |
| 340 | MANDI HOUSE | L-3/6 | MDHS-3 (3), MDHS-6 (6) |
| 492 | DWARKA SECTOR 21 | L-3/AEL | DSTO (3), DSTO-AEL (AEL) |

For an approved interchange, set the status to **choose_line** and enter the
approved local codes separated by semicolons in **station_code**. Enter their
matching lines separated by slashes in **station_line**, in the same order.
For example, Rajiv Chowk uses **RCK;RCK-3** and **2/3**. The OPS line is **L-2/3**.
Different approved local spellings are supported, including Kirtinagar and
Kirti Nagar, or DWARKA 21 and the OPS name DWARKA SECTOR 21.

For North Pitampura use **NPPR;PHVR** and **8/8**, with OPS line **L-8**.
The selected record is checked on both draft save and direct submission.
No incident line or station is preselected on a fresh memo form.
When editing in Excel, format the station line column as Text to preserve values
such as **1/2** and **8/8** instead of converting them into dates.

MAYUR VIHAR I-7 maps to MVPI-7, MAYUR VIHAR POCKET I maps to MVPO, and
Punjabi Bagh Halt maps to PBGW, following the owner's updated candidate list.

The candidates column retains the human-reviewed source references. Approved
codes are explicit import inputs. A missing or inactive target leaves its whole
entry under review. Changing a mapping or target after login is checked again
when opening or saving a new memo. Duplicate mappings for the same normalized
OPS name fail closed instead of selecting an arbitrary record.

To block a previously approved name, set `status=review`, clear both target
columns, explain the reason, and reimport. Omitted rows are retained in the
database. The app rechecks approved line choices when opening and saving each
new memo, including in existing sessions. The worksheet is a manual checklist and
the importer prints the current review list from the file on each run.

The approved-choice migration preserves existing choice rows while allowing
multiple stations on one line. Its rollback refuses to discard same-line choices.
Rolling back the original mapping schema drops the mapping table and its data. It does not change local
stations; audit history remains. Back up the mapping file and table before rolling
back a populated installation.

## Verification notes

The related PHP check passed with 57 tests and 400 assertions. Eight final checks
also passed after the confirmation display and rollback guard updates. Coverage
includes all five newly approved interchanges, different approved local spellings,
North Pitampura's same-line station choice, draft creation, direct submission,
serial numbers, revoked choices, duplicate aliases, transactional audit records
and reimport behavior. The 46 frontend tests, Pint and a Vite build passed.
The build output was checked in a temporary container directory.

All 264 imported OPS names were checked through the local MySQL login resolver
with zero failures. Reimport validation reports 257 single targets, seven selectable
mappings, zero pending reviews and zero changes. The worksheet retains all reviewer
notes. The source station table was preserved.

The six outstanding SSO failures were subsequently fixed in SDM. Tokens issued
directly by OPS continue to work without `state` or `exp`. A signed state, when
present, must match a fresh browser session. The signed `time` claim controls
expiry, and a supplied `exp` must agree with it. Logout restores the validated OPS
return page, and normal SDM login clears previous OPS session context.

The SSO, authentication, station mapping and simulator group passed 189 tests
with 1,019 assertions. Live local checks passed for all seven selectable mappings
and two fixed stations using signed tokens without state or exp. Replay,
expired-token and unmatched-state requests were rejected. The state-bound
simulator also passed, as did 46 frontend tests, the asset build and Pint.
Production still requires its own dry run against its current station table.
