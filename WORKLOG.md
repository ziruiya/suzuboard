# Blueprint replenishment unlock

- Started on `review/blueprint-replenish-20261205` at pristine `e2c5588`. Started the serial full PHPUnit baseline in `lab-php:8.2` with SQLite in memory, matching Composer dependencies, and networking disabled.
- Confirmed the admin build action delegates to replenishment. Its post-commit advance will therefore use the shared replenishment path.
- Baseline without the joint LOG3 fixture mount: `Tests: 995, Assertions: 65278, Errors: 37, Failures: 7, Skipped: 22.` The extra error against the recorded 43-name baseline was `ZJointLog3ATest::test_joint_real_payload_ingest_correlate_l1_l2`. Located its existing synthetic fixture under `/tmp/joint-rd` for the full reruns.
- Implemented the template resolver, atomic relay-kit creation, ACK/DNS advancement, verification, evaluator R factor, alert output, and lifecycle sweep. The installed Artisan command rejected `--filter`; the Enterprise run uses the equivalent PHPUnit filter directly.
- The first Enterprise run reported `Tests: 209, Assertions: 1438, Errors: 7, Failures: 2.` Fixed the new fixtures to enable their relay machines and use a real, structurally valid second kit for the inconsistent-template case. Updated the migration test that still expected the pause-era exception.
- Focused relay tests after those fixture fixes: `OK (9 tests, 134 assertions)`. Added explicit full-relay, ingress collision, and transactional rollback coverage before the complete Enterprise run.
- Final Enterprise filter: `OK (212 tests, 1572 assertions)`.
- PHP lint passed for all 11 touched PHP files. Started serial full-suite runs from fresh archives of pristine `e2c5588` and candidate `fd329ab`, each with the same test fixture and dependency mounts.
- Used the existing server-side sort field for 321/322. Inventory node rows carry the alias and ports, while subscription ordering reads their linked servers.
- Deliberate pause-era test changes:
  - `EnterpriseBlueprintEvaluatorTest::test_t01_complete_migrated_kit_passes_all_checks` now asserts R is true for a valid template. The shared evaluator fixture now uses the role-letter alias shape.
  - `EnterpriseBlueprintEvaluatorTest::test_m08_pauses_replenishment_without_raising_an_alert_and_builder_still_throws` became `test_migrated_replenishment_is_eligible_only_while_a_gap_exists`.
  - `EnterpriseBlueprintEvaluatorTest::test_r2_whole_purpose_binding_loss_preserves_migrated_gates` now expects the structural build gate to reject missing bindings.
  - `EnterpriseRelayMigrationR2Test::test_builder_gates_cover_buildkit_and_attachrules` became `test_builder_rejects_partial_migration_and_attachrules_still_rejects_migrated_kits`. The test still exercises the original attach guard.
- Pristine full suite with the fixture mounted: `Tests: 995, Assertions: 65373, Errors: 36, Failures: 7, Skipped: 22.` The failure-name set exactly matched the 43 recorded names.
- Candidate full suite: `Tests: 1007, Assertions: 65524, Errors: 36, Failures: 7, Skipped: 22.` All 43 failure names matched the pristine run exactly. No Enterprise test appeared in the failure set.

## Acceptance rework on `a17682b`

- Matched the legacy stock group format by using unpadded sequence numbers and updated the group name assertion.
- Made the oldest-first in-flight sweep include VERIFYING kits with completed bindings only. These kits now retry verification and refresh the inventory level through the advance path. Added a regression test that starts before verification, reaches READY, and confirms a second sweep has no work.
- The first Enterprise run caught a direct status write in the regression fixture. Switched the fixture to the guarded inventory transition and reran the Enterprise filter serially in `lab-php:8.2`. Result was `OK (213 tests, 1579 assertions)`.
- PHP lint passed for both touched PHP files, and `git diff --check` passed.

## R2 targeted review fixes on `91c1507`

- M-01 rejects a shared primary and backup alias letter. The regression fixture verifies evaluator factor R is false, the public builder throws, and all row counts remain unchanged.
- M-02 checks every eligible reference alias and requires one consistent IPv4 address. Missing or malformed records, conflicting references, and a configured relay address mismatch fail before DNS creation. HTTP 500 lookup responses leave bindings waiting, and the next healthy pass completes them.
- M-03 returns immediately when a kit starts a pass with a failed binding. The broken primary ACK test verifies that direct retries and the in-flight sweep leave the backup binding at RULE_CREATED even after its ACK arrives, with zero DNS requests.
- M-04 validates inventory rule, server, node, relay rule, and current snapshot facts at APPLIED and again before each DNS attempt. The pass checks all DNS candidates before processing any of them. Six fact drift cases and a SNAPSHOT_DONE retry with landing target drift verify that no DNS records are created.
- PHP lint passed for all three changed PHP files, and `git diff --check` passed.
- Serial Enterprise filter in `lab-php:8.2` reported `OK (228 tests, 1702 assertions)`.
- Serial full suite in the same environment with the joint LOG3 fixture mounted reported `Tests: 1023, Assertions: 65654, Errors: 36, Failures: 7, Skipped: 22.` The combined error and failure name set matched the pristine 43-name baseline exactly, with zero additions or omissions.

## R3 targeted review fix on `364e731`

- M-04-R1 checks the relay rule's forwarding host and integer port against the validated inventory rule. Two drift cases verify that advance fails the binding before sending any Cloudflare request.
- PHP lint passed for both touched PHP files, and `git diff --check` passed.
- Serial Enterprise filter in `lab-php:8.2` reported `OK (230 tests, 1718 assertions)`.
- Serial full suite in the same environment with the joint LOG3 fixture mounted reported `Tests: 1025, Assertions: 65670, Errors: 36, Failures: 7, Skipped: 22.` The combined error and failure name set matched the pristine 43-name baseline exactly.
