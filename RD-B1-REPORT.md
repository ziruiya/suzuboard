# RD-B1 Report

Usage tag: Xboard LOG2-REDESIGN B1

## Changed files

- `app/Services/Log2/ForensicReport.php`
- `app/Services/Log2/ForensicInbox.php`
- `app/Console/Commands/Log2Reconcile.php`
- `tests/Feature/Log2/ForensicDiagnosticsTest.php`
- `docs/log2-forensic-schema.md`
- `RD-B1-REPORT.md`

No migrations, DB schema fields, score grades, weights, P-02 consumption logic, commit, or push changes were made.

## Block 1 — Header consumption

`dropped_counter_base_unverified` is now optional in the envelope whitelist and must be a boolean when present. It is included in the immutable cross-shard header digest, so true, false, and absent remain distinct and disagreement conflicts. The normalized parsed report keeps absent absent rather than converting it to false. It is not added to a database column or window/fact persistence.

## Block 2 — Consumer documentation

The Panel schema document now states that saturated-window counts are successfully-recorded observations that may be incomplete, that coverage 1.0 proves only complete shard delivery, and the true/false/absent semantics of `dropped_counter_base_unverified`. It also records the frozen P-02 definitions for `domain_target_sessions` and `carried_domain_unattributed_sessions`.

The existing Panel consumption code already satisfied the contract; only documentation and integration tests were needed. No P-02 code path was changed.

## Block 3 — P-04 reconciliation

- Reconcile now uses a unified effective-M1 snapshot with ordered `(user_id, evidence_present, observed_seconds)` facts.
- Activity evidence takes precedence over fallback evidence for a user; fallback content is included in the projection.
- Fingerprints use window identity, effective M1 evidence, and ordered generation context.
- Each reconciled window snapshots M1 once, uses that snapshot for fingerprint and quality, and commits them atomically in the existing window/fact transaction.
- The reconcile command passes the same snapshot to fingerprint comparison and recomputation.
- The 600-window test is substantive: it pre-seeds windows, facts, fingerprints, and qualities; changes only the tail fallback fact; runs two reconcile rounds; and asserts tail fingerprint, tail quality, and unchanged neighboring quality.

## Acceptance tests

- `PERS-T15`:
  - `test_pers_t15_dropped_counter_header_true_false_and_absent_are_consumed`
  - `test_pers_t15_dropped_counter_header_non_bool_is_rejected`
  - `test_pers_t15_dropped_counter_header_cross_shard_disagreement_is_rejected`
- `P04-T1`: `test_p04_t1_fallback_effective_content_change_with_same_receipt_recomputes`
- `P04-T2`: `test_p04_t2_no_evidence_is_distinct_from_legitimate_zero_seconds`
- `P04-T3`: `test_p04_t3_activity_fallback_switching_uses_correct_effective_facts`
- `P04-T4`: `test_p04_t4_concurrent_m1_change_preserves_one_snapshot_consistency`
- `P04-T5`: `test_p04_t5_reconcile_600_window_tail_has_value_assertions`
- `P04-T6`: `test_p04_t6_cv_14_failed_apply_rolls_back_counts_and_retry_rescans_no_skip`

## CV-04 decimal coverage verification

The candidate already normalizes coverage DECIMAL values before string/value assertions. `test_cv_04_late_valid_shard_recomputes_all_window_rows` converts each fact's `coverage_ratio` with `number_format((float) ..., 6, '.', '')` before comparing it to `1.000000`; no DECIMAL-string-only comparison remains in that assertion.

## Validation

I could not execute the PHP toolchain in this environment: direct PHP/shell access was denied by the runtime permission gate. I therefore did not claim suite results. The PHP files were not available to a successful local lint run.

## B1R — test-expectation correction

Usage tag: Xboard LOG2-REDESIGN B1R

Corrected only the two B1R test expectations that were derived incorrectly:
`test_p04_t1_fallback_effective_content_change_with_same_receipt_recomputes` and
`test_p04_t5_reconcile_600_window_tail_has_value_assertions` now expect post-reconcile
`evidence_quality` to be `LOW`. The test fixtures establish a carried-domain deduction and
change effective M1 observed seconds from 300 to 299: total deductions are 2
(carried domain +1, seconds below 300 +1), producing score 1 (`LOW`).

The P04-T1 test also asserts the pre-reconcile grade was `MED`, and the P04-T5 test derives
and asserts the equivalent pre-change `MED` grade from the frozen scoring rules. The tests
retain their fingerprint and neighbor-unchanged assertions.

The coordinator's PHPunit run remains the verification of record: 49 tests ran with exactly
the two named failures, and the product-computed `LOW` grades were confirmed correct. No
product code, commit, or push changes were made.
