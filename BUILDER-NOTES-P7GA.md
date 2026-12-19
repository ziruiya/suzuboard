# Builder notes — Plan 7 Gate A WP-1–WP-5

## Files changed

- `app/Console/Commands/MachinePlanSeed.php`
- `app/Http/Controllers/V2/Admin/EnterpriseInventoryController.php`
- `app/Http/Controllers/V2/Admin/MachineFulfillmentController.php`
- `app/Models/MachineFulfillment.php`
- `app/Services/Enterprise/EnterpriseKitBuilderService.php`
- `app/Services/Machine/MachineExclusivityGuard.php`
- `app/Services/Machine/MachineFulfillmentService.php`
- `app/Services/Machine/MachineNodeProvisioner.php`
- `app/Services/Machine/MachineNotificationService.php`
- `app/Services/Relay/MachineRoleService.php`
- `app/Services/Relay/RelayMachineService.php`
- `database/migrations/2026_12_01_000001_add_contract_deadline_to_suzu_machine_fulfillments.php`
- `resources/views/admin/machine-fulfillment.blade.php`
- `tests/Feature/Machine/MachineFulfillmentFlowTest.php`
- `tests/Feature/Machine/Plan7ContractClockTest.php`
- `tests/Feature/Machine/Plan7ExclusivityGuardTest.php`
- `tests/Feature/Machine/Plan7LaunchCapTest.php`
- `tests/Feature/Machine/Plan7PlanContentTest.php`
- `tests/Feature/Machine/Plan7ReclaimEvidenceGateTest.php`

## New Plan7 tests and results

- `Plan7ExclusivityGuardTest`: **not run** — the requested Docker execution was denied by the command permission gate.
- `Plan7ReclaimEvidenceGateTest`: **not run** — same blocker.
- `Plan7LaunchCapTest`: **not run** — same blocker.
- `Plan7ContractClockTest`: **not run** — same blocker.
- `Plan7PlanContentTest`: **not run** — same blocker.
- `git diff --check` passed. The frozen plan copy was compared line-for-line with the brief and matched.
- Host `php` is unavailable, so no local PHPUnit fallback was possible.

## Full-suite comparison vs baseline

The supplied `baseline-p7ga.txt` contains 43 unique failure names and matches `junit-p7ga-base.xml` exactly (43 failures). The required after-suite command was attempted, but Docker execution was denied; `junit-p7ga-after.xml` was not produced. Therefore an after-run failure set is unavailable, and zero new failures **cannot be verified**.

## Candidate commit

`51e8186437116d447962d2827d68d705ff92ea05`

## FIX-1

### Files changed

- `app/Services/Machine/MachineFulfillmentService.php`
- `tests/Feature/Machine/Plan7LaunchCapTest.php`
- `tests/Feature/Machine/Plan7ExclusivityGuardTest.php`

### New commit

## FIX-6

- Qualified `ServerService::getAvailableUsers()`'s joined `group_id` as `v2_user.group_id`; audited the joined availability queries and left already-qualified `u`, `d`, `transfer_enable`, `expired_at`, `banned`, and `plan_id` references intact.
- Added confirmed-region-retirement teardown for the old machine, dedicated nodes, and dedicated group grants while preserving the retired machine ID ownership record.
- Repaired reclaim evidence, SLA awaiting-choice setups, the traffic command entry point, and the region-switch retirement test flow.
- PHPUnit was not run as requested; Docker was not run.

## FIX-5

### Per-group files

- G1: `app/Models/User.php`, `app/Services/UserService.php`, `app/Console/Commands/CheckTrafficExceeded.php`, `app/Services/ServerService.php`, `tests/Feature/Machine/Plan7UnlimitedTrafficTest.php`
- G2: `database/migrations/2026_12_01_000002_add_region_retirement_to_suzu_machine_fulfillments.php`, `app/Models/MachineFulfillment.php`, `app/Services/Machine/MachineFulfillmentService.php`, `app/Services/Machine/MachineExclusivityGuard.php`, `app/Http/Controllers/V2/Admin/MachineFulfillmentController.php`, `app/Http/Routes/V2/AdminRoute.php`, `tests/Feature/Machine/Plan7RegionSwitchRetirementTest.php`
- G3: `app/Services/Machine/MachineExclusivityGuard.php`, `app/Services/Machine/MachineNodeProvisioner.php`, `app/Services/Machine/MachineFulfillmentService.php`, `BUILDER-NOTES-P7GA.md`
- G4: `app/Services/Machine/MachineFulfillmentService.php`, `app/Http/Controllers/V2/Admin/MachineFulfillmentController.php`, `resources/views/admin/machine-fulfillment.blade.php`, `tests/Feature/Machine/Plan7ReclaimEvidenceGateTest.php`
- G5: `tests/Feature/Machine/Plan7LaunchCapMysqlRaceTest.php`, `tests/Feature/Machine/fixtures/launch_cap_race.php`

### G3 lock-order map

| Chain | Required lock order |
|---|---|
| Provision adoption/creation | `ServerMachine` row first, then `MachineFulfillment` row |
| Backfill IP | resolve fulfilment, lock `ServerMachine` if present, then lock `MachineFulfillment` |
| Deliver / assignWithinOpen | lock `ServerMachine` if present, then lock `MachineFulfillment`, then user / ancillary rows |
| Suspend / resume | resolve fulfilment, lock `ServerMachine` if present, then lock `MachineFulfillment` |
| Reclaim step | resolve fulfilment, lock `ServerMachine` if present, then lock `MachineFulfillment` |
| Record region choice | resolve fulfilment, lock `ServerMachine` if present, then lock `MachineFulfillment` |
| Confirm region retirement | resolve fulfilment/snapshot, lock retired `ServerMachine` if present, then lock `MachineFulfillment` |

The map is also documented in `MachineExclusivityGuard`.

### G1 transfer_enable audit

Patched serving/availability gates:
- `App\Models\User::hasUnlimitedTraffic()` and `UserService::isAvailable()`
- `UserService::getAvailableUsers()`
- `CheckTrafficExceeded::checkUsers()` skips plan-7 users
- `ServerService::getAvailableUsers()` and `ServerService::getAvailableServers()` use plan-7 unlimited semantics

Deliberately unpatched:
- Protocol subscription rendering, admin traffic display, MailService traffic warnings, GiftCard and Order traffic accounting, `getUnAvailbaleUsers()`, and billing/user traffic fields remain quota-based. No global reinterpretation of `transfer_enable=0` was added.

## FIX-7

- Qualified `CheckTrafficExceeded::checkUsers()`'s pending-user filter as `v2_user.id` to avoid ambiguity with `v2_plan.id`.
- Audited the `v2_plan` joins in changed files since `be49f64`: `CheckTrafficExceeded`, `UserService::getAvailableUsers()`, and `ServerService::getAvailableUsers()`. The latter two already qualify all queried `id`, `group_id`, `u`, `d`, `transfer_enable`, `expired_at`, `banned`, and `plan_id` references; no other ambiguous references found.

## FIX-4

- Imported `MachineFulfillmentService` in `MachineErFixesTest` to resolve the launch-cap setting in the test namespace.
- Replaced the MySQL-only skipped launch-cap concurrency test with an interleaved same-connection transaction/savepoint race that runs under SQLite and verifies the rejected checkout leaves exactly one fulfilment for order A.
- PHPUnit was not run as requested; the coordinator will run it. Docker was not run.
- The FIX-4 note remains uncommitted.

`4f02ce3`

`396b622`

## FIX-8

- Set the launch cap to 0 while creating both race-test orders, clear their fulfilment rows, then set the cap to 1 before launching the race processes.
- The race test was not run; Docker was not run.
- This note remains uncommitted.

## FIX-2

- Reworked only `Plan7LaunchCapTest::test_reclaim_pending_is_excluded_only_for_the_same_user_repurchase` to reach `RECLAIM_PENDING` through delivery, expiry, and lifecycle ticks.
- Added assertions that another user's checkout remains launch-cap blocked, while the original user repurchase creates a distinct fulfilment tied to its own order and leaves the old fulfilment reclaim-pending.
- PHPUnit not run as requested; coordinator will run it.
- Test file committed separately; this note remains uncommitted.

## FIX-3

### Files changed

- `app/Console/Commands/MachinePlanSeed.php`
- `app/Services/Machine/MachineFulfillmentService.php`
- `app/Services/Machine/MachineNodeProvisioner.php`
- `tests/Feature/Machine/MachineErFixesTest.php`
- `tests/Feature/Machine/Plan7ExclusivityGuardTest.php`
- `tests/Feature/Machine/Plan7LaunchCapTest.php`
- `tests/Feature/Machine/Plan7PlanContentTest.php`

### M04 governance semantics

`GovSpeedEnforcementService` evaluates a 24-hour rolling window and, for LIMITED rows, re-evaluates only at the fixed 24-hour expiry. If still over threshold, it extends the expiry by another 24 hours; if under threshold, it releases the limit. The existing sentence “限速持续 24 小时、期满自动复评，用量回落后自动恢复” therefore matches the implementation and was left unchanged apart from the requested unit precision substitutions.

### New commit

## FIX-9

- Corrected `Plan7LaunchCapMysqlRaceTest` to resolve the race fixture from `tests/Feature/Machine/fixtures/`.
- The race test was not run; Docker was not run.
- This note remains uncommitted.

## FIX-10

- Committed the race test's seed data before spawning child processes so their separate connections can see it.
- The race test was not run; Docker was not run.
- This note remains uncommitted.

## FIX-11

### Per-group files

- G1: `app/Services/Machine/MachineFulfillmentService.php`, `app/Services/Machine/MachineNodeProvisioner.php`, `tests/Feature/Machine/Plan7RegionSwitchRetirementTest.php`, `tests/Feature/Machine/Plan7ExclusivityGuardTest.php`
- G2: `app/Services/Machine/MachineFulfillmentService.php`, `app/Http/Controllers/V2/Admin/MachineFulfillmentController.php`, `app/Http/Routes/V2/AdminRoute.php`, `resources/views/admin/machine-fulfillment.blade.php`, `tests/Feature/Machine/Plan7ReclaimEvidenceGateTest.php`, `tests/Feature/Machine/MachineFulfillmentFlowTest.php`
- G3: `app/Services/Machine/MachineFulfillmentService.php`, `tests/Feature/Machine/Plan7RegionSwitchRetirementTest.php`, `tests/Feature/Machine/Plan7ContractClockTest.php`
- G4: `tests/Feature/Machine/Plan7UnlimitedTrafficTest.php`

G3 tick finding: no terminal-state SLA/contract selection leak found in the outer tick; it uses `IN_FLIGHT_STATUSES` for SLA/contract processing. Internal SLA reset now uses the shared `resetInternalSlaClock()` helper for direct and confirmed retirement switches.

G4 leak finding: no production authorization leak found; lifecycle coverage is evidence-only and remains in `Plan7UnlimitedTrafficTest`.

## FIX-12

- VPS reclaim evidence validation now collects missing or invalid required fields together with `vendor_name`/`vendor_instance_id` binding mismatches in one `InvalidArgumentException`.
- Aligned reclaim evidence fixtures with the fulfilment's recorded vendor binding and kept stopped-disposal assertions and the `RECLAIMED` outcome.
- Converted the status-change resume and region-retirement risky tests into explicit exception and unchanged-state assertions.
- PHPUnit was not run as requested; the coordinator will run it. Docker was not run.

## FIX-13

- Files changed: `app/Services/Machine/MachineFulfillmentService.php`, `app/Http/Controllers/V2/Admin/MachineFulfillmentController.php`, `tests/Feature/Machine/MachineFulfillmentFlowTest.php`, `tests/Feature/Machine/Plan7ReclaimEvidenceGateTest.php`, `tests/Feature/Machine/Plan7RegionSwitchRetirementTest.php`, and this note.
- `MachineNodeProvisioner::provision()` already rejects the pending switch immediately after the fulfilment row is locked: `if ($fulfillment->region_switch_pending) {` / `throw new \InvalidArgumentException('region switch retirement is pending');`. Added a real pending `SWITCH_REGION` provision regression test; no production code change was needed.
- Resume now locks the user after locking the fulfilment and checks expiry on that row. `suspend()` has no plain user read; its `stopEntitlement()` helper already uses `User::lockForUpdate()->find(...)`.
- Reclaim stores only `pre_revocation_token_hash = hash('sha256', $oldToken)`. Rotation checks compare this fingerprint with the current machine token fingerprint; admin detail redacts legacy plaintext checklist values.
- f02b facts are accepted only when: `revoked_at` and `checked_at` parse and `revoked_at <= checked_at <= now`; `_revocation.machine_id` and `f02c_token_rotated.machine_id` both equal the current fulfilment machine ID; the machine exists and `is_active` is false; the node rows exactly cover `nodeIds()` and every row has `enabled === false` and `show === false`; f02c says `token_rotated === true`; and the stored 64-hex pre-revocation fingerprint differs from `hash('sha256', current machine token)`. Verification results must also name exactly those node IDs and each be `denied`. Final reclaim recalculates these predicates, including the binding and time window.
- SLA processing locks and re-reads the fulfilment before any marker or notification; it returns silently unless its current status remains in `IN_FLIGHT_STATUSES`. The outer `whereIn` query remains unchanged.
- Added focused coverage for the pending provision guard, expiry on resume, secret-free checklist and token rotation, invalid timestamp/binding/rotation rejection, terminal f02b time validation, and stale-status SLA skip. PHPUnit was not run; the coordinator will run it. Docker was not run.

## FIX-14

- The rotation predicate read the machine through the default read connection even though the machine row was locked, allowing a stale replica token to pass the fingerprint comparison. It now reads the current token from the write connection; the regression fixture explicitly confirms the current token still matches the pre-revocation fingerprint while f02c claims rotation.

## FIX-15

- Rebuilt the unchanged-token regression by writing the revocation fingerprint, f02c claim, inactive machine, and disabled-node facts directly, avoiding the token-rotating reclaim flow. The test rejects f02b when the current token matches the stored fingerprint and accepts the identical verification payload after the token changes; PHPUnit was not run per coordinator instructions.

## FIX-16

`recordUserChoice()` now rechecks `region_switch_pending` on the locked fulfilment before accepting a region switch, preventing a concurrent retirement from being overwritten. Added a regression that simulates the concurrent database update, verifies no switch-side state changes on rejection, and confirms the same choice succeeds when the row is not pending; PHPUnit was not run per coordinator instructions.
