# Step 2 run incident: overlapping audit-on runs (not an engine crash)

The audit-on rerun of the group suite (after the `withdraw-submit:` stream change) was started three times:

1. foreground, cut off by the tool session (no output returned to the agent);
2. background via the tool, cut off the same way;
3. detached `Start-Process` (this attempt did not run any test: `docker` was not on the PATH of the detached shell; its output said so).

Before restarts 2 and 3 the agent checked the test database with `php artisan tinker` and saw no sessions and no rows. That check was **invalid**: tinker's `DB::select` used the read replica (the app `.env` defines read hosts), so `pg_stat_activity` and row counts came from a replica. The `docker exec` processes of attempts 1 and 2 were very likely still running in the container, so those two runs overlapped on the shared test database. The resulting file showed interleaved output of more than one run and 2+ failures (`QueryException`, `AuditUnavailableException` in `BulkWithdrawalApprovalTest`, plus many interrupted lifecycle tests). That output is kept as `step2-audit-on-groups-INVALID-overlapping.txt` and is **not** used as evidence of anything.

Corrective action: the check now reads the PRIMARY (`DB::select($sql, [], false)`), and the host was checked for running `docker.exe` clients. Both were clear (only one idle dev-DB session on `paymentexchange`; test DB `paymentexchange_test` with zero rows, no leftover `phase2b3_*` trigger). The test DB did not need a reset (every test uses `DatabaseTransactions`; nothing was committed). The audit-on group run was then repeated once, alone: `step2-audit-on-groups.txt`.

Second incident (a real engine restart): the final-code audit-on directory run (`tests/Feature/Governance`, `Audit`, `Fintech`, `Hotfix`) stopped after 354 s with docker client exit -1. Afterwards every container showed a fresh uptime (about 11 to 17 minutes), i.e. the Docker Desktop engine restarted mid-run. Partial output kept as `step2-audit-on-dirs-LOST-engine-restart.txt` (no failure in the part that ran; it is not counted). The test DB was checked on the primary (0 rows, no leftover trigger, no client session), no reset was needed, and the run was repeated once as `step2-audit-on-dirs.txt`.
