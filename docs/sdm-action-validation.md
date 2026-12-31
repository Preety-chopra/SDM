# SDM action validation

SDM forms validate required inputs before opening confirmation dialogs or submitting. The backend continues to enforce authorization, current workflow state, eligible recipients, database relationships, and file contents.

Bulk verification and bulk handover have no application-level SDM count limit. Page size only controls the table display. Selection persists across pages within the same user's queue and filters; hidden form inputs carry selected IDs from other pages. **Clear selection** resets the batch. The server checks every selected SDM when the action is submitted.

## Regression coverage

`tests/Feature/SdmFrontendValidationParityTest.php` renders actual Blade forms and compares the production JavaScript validator with the corresponding Laravel Form Request. It covers valid inputs, missing required fields, whitespace-only values, length and numeric boundaries, eligible recipients, acknowledgement, and upload constraints.

| Area | Coverage |
| --- | --- |
| Workflow actions | General, AFT, CMC-initiated, and legacy routes; every rendered action for the assigned role |
| Bulk actions | CMC verification, Line handover, AM/CMC forwarding, SM/CMC assignment/forward/return, AM/CMC approval forward/return |
| Authorization | All ten roles against each bulk endpoint |
| Reassignment | SM and Line handovers, SC changes to the forwarded SM, CMC staff/team lead reassignment |
| Creation | SC, SM, CMC, AFT, and administrator drafts and submissions |
| Penalty lifecycle | Penalty letter, objection, deduction, final approval acknowledgement |
| Uploads | Supporting attachments, legacy evidence, assessment PDF, and lifecycle documents |

Drafts may be incomplete, but supplied values must still be valid. The next full submission restores all required fields. Dy. HOD/AFT has no SDM action page; its SDM-page access denial is covered.

The parity runner checks client-observable input rules. Actual workflow transitions, atomic failures, recipient eligibility, and audit records remain covered by feature tests, including successful verification of 16 SDMs and handover of 31 SDMs. JavaScript tests cover larger selections and selection persistence, isolation, restoration, and clearing.

## Commands

Run through the project's Sail environment:

```bash
./vendor/bin/sail artisan test tests/Feature/SdmFrontendValidationParityTest.php
./vendor/bin/sail artisan test tests/Feature/CmcStaffBulkVerificationTest.php tests/Feature/BulkLineManagerHandoverTest.php tests/Feature/BulkMemoForwardingTest.php
./vendor/bin/sail npm run test:js
./vendor/bin/sail npm run build
```

The existing test bootstrap requires the isolated in-memory testing database and rejects development database configuration.
