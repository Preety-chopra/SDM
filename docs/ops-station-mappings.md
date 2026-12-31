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

- [Complete import file](../database/data/ops-station-mappings.csv): all 264 OPS names.
- The [review worksheet](ops-station-mapping-review.csv) retains the 75 initial
  entries, including the resolved Kashmere Gate row and reviewer notes.
  The 74 entries still awaiting review include 47 source matches and 27 additional
  local database mismatches. Candidate IDs refer to the supplied CSV.
- 216 entries have a unique same-line match after formatting cleanup.

The current development database has 289 station records rather than the CSV's 290.
Some station codes and line assignments also differ. Consequently, the local import
activates 189 single stations and one station with a line choice. The remaining
74 are blocked for review. A database matching the supplied CSV can activate
216 single stations and one station with a line choice, leaving 47 for review.

The files were derived from `operation_30122026.sql` and `stations.csv` supplied
on 31 December 2026. The SQL was parsed as text and was never executed. Its OPS
station IDs are reference metadata, not claims required from the token. CSV
`stations.id` is the local primary key; the separate CSV `station_id` column is
not an OPS identifier.

To prepare the initial file, names were compared within the OPS line after
removing formatting characters and an explicit OPS line suffix. That comparison
was used only to prepare explicit mappings; login never performs that cleanup.
Nonidentical spellings, expanded/old names, and combined OPS lines were left for
review. In particular, sector 08 versus sector 8 is pending rather than inferred.

Source SHA-256 checksums:

```text
operation_30122026.sql  512a6851ca2573aad874645a3d4837b1c89a01ce15d5b28a21fa16d05ef3e647
stations.csv           c1877cb9b997a03d1aee9b7a912709a2dab06063e53d53c2b4afe1bc061e8d0b
```

## Install and validate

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

For an approved interchange with identical station names, set the status to
**choose_line**, leave the station code empty and enter the slash-separated
lines from OPS in the station line column, such as **1/2** for row 262. The
importer requires exactly one active station with the same full name on each
active line. A missing or duplicate match leaves the whole entry under review.
The candidates column is for human review only. The other five interchanges
remain under review until their line assignments are confirmed.

To block a previously approved name, set `status=review`, clear both target
columns, explain the reason, and reimport. Omitted rows are retained in the
database. The app rechecks approved line choices when opening and saving each
new memo, including in existing sessions. The worksheet is a manual checklist and
the importer prints the current review list from the file on each run.

Schema rollback drops the mapping table and its data. It does not change local
stations; audit history remains. Back up the mapping file and table before rolling
back a populated installation.

## Verification notes

The mapping and related station tests pass (30 tests), including full-name
normalization, distinct line suffixes, unknown/ambiguous/inactive targets, local
database mismatches, transactional audits, reimport, dry run, and schema rollback.
Two HTTP tests additionally verify full-name login with the existing token fields
and rejection/auditing of a pending mapping. Pint passes for changed PHP files.

The pre-change SSO suite had 12 failing cases. After updating its fixtures to use
explicit full-name mappings, 52 cases pass and six still fail around the pre-existing
browser-state, optional `exp`, and logout-return contracts. This change does not
modify token verification or restore that older SSO contract; the remaining failures
need a separate decision about the token/flow actually supported by OPS.

A full-suite run was attempted and interrupted after more than 12 minutes. Its
partial output contains 425 case markers, including 14 failures, and no final
JUnit report. Full-suite health is therefore unverified; the targeted results
above were completed separately against the final mapping fixtures.
