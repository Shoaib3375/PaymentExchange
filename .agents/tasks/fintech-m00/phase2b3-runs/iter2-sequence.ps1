# Phase 2B-3 review iteration 2: runs the post-fix verification strictly one after another (one docker exec at a
# time) through iter2-run.ps1. Progress lines go to iter2-sequence.log.
$ErrorActionPreference = 'Continue'
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
Set-Location $dir
$log = Join-Path $dir 'iter2-sequence.log'
function Step([string]$Name, [string]$Title, [string[]]$EnvVars, [string[]]$Cmd) {
    "$((Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')) START $Name" | Add-Content $log
    & (Join-Path $dir 'iter2-run.ps1') -Name $Name -Title $Title -EnvVars $EnvVars -Cmd $Cmd | Out-Null
    $tail = (Get-Content (Join-Path $dir $Name) | Where-Object { $_ -match 'Tests:|exit_code' }) -join ' | '
    "$((Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')) END $Name $tail" | Add-Content $log
}
$callers = @('tests/Feature/Phase2b1/PhaseTwoRollbackGuardTest.php','tests/Feature/Phase2b1/StagingRollbackDrillTest.php','tests/Feature/Phase2b2/CommandOutcomeTest.php','tests/Feature/Phase2b3/ActivationGatesTest.php','tests/Feature/Phase2b3/AuditRequiredGateTest.php','tests/Feature/Phase2b3/RecoveryMatrixGapsTest.php','tests/Feature/WithdrawalHolds/WithdrawalHoldCommandsTest.php')
Step 'iter2-final-r2-command-callers.txt' 'R2 decision A on committed HEAD: the 7 test files that call rollback-check or migration-preflight (DISABLED exit 1, NOT_APPLICABLE unchanged, integrity-check exit unchanged), audit at its default' @() (@('php','artisan','test') + $callers)
Step 'iter2-final-r2-command-callers-audit-on.txt' 'R2 decision A on committed HEAD: the same 7 test files with FINTECH_AUDIT_ENABLED=true' @('FINTECH_AUDIT_ENABLED=true') (@('php','artisan','test') + $callers)
Step 'iter2-final-audit-on-groups.txt' 'FINTECH_AUDIT_ENABLED=true: phase2b3 groups + withdrawal-holds, phase2b1, phase2b2, bulk-approval on committed HEAD' @('FINTECH_AUDIT_ENABLED=true') @('php','artisan','test','--group=phase2b3-audit','--group=phase2b3-governance','--group=phase2b3-followups','--group=phase2b3-gates','--group=withdrawal-holds','--group=phase2b1','--group=phase2b2','--group=bulk-approval')
Step 'iter2-final-concurrency-dir-audit-on.txt' 'FINTECH_AUDIT_ENABLED=true (inherited by the worker processes): tests/Feature/Ledger/Concurrency by path on committed HEAD' @('FINTECH_AUDIT_ENABLED=true') @('php','artisan','test','tests/Feature/Ledger/Concurrency')
# The harness tearDowns do not delete audit rows, and two pre-existing tests leave 'created' activity rows of
# worker-created users. Remove exactly those from the TEST DB so later runs start from the step 4 state; record it.
$state = Join-Path $dir 'iter2-final-concurrency-audit-on-db-cleanup.txt'
$img = docker inspect payment-exchange-db-primary --format '{{.Config.Image}} {{.Image}}'
@("# Phase 2B-3 review iteration 2: test DB cleanup after iter2-final-concurrency-dir-audit-on.txt ($((Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')))",
  "# ran in payment-exchange-db-primary ($img) with psql -U dbuser on paymentexchange_test only; no PHP, so no php -v") | Set-Content $state -Encoding utf8
docker exec payment-exchange-db-primary psql -U dbuser -d paymentexchange_test -At `
  -c "select 'before: fae='||count(*)||' streams='||count(distinct stream_id) from financial_audit_entries" `
  -c "select 'before: users='||(select count(*) from users)||' wallets='||(select count(*) from wallets)||' activity_log='||(select count(*) from activity_log)||' activity_log_without_user='||(select count(*) from activity_log a where a.subject_type='App\Models\User' and a.description='created' and not exists (select 1 from users u where u.id=a.subject_id))" `
  -c "begin; set local session_replication_role = replica; delete from financial_audit_entries; delete from activity_log a where a.subject_type='App\Models\User' and a.description='created' and not exists (select 1 from users u where u.id=a.subject_id); commit;" `
  -c "select 'after: fae='||count(*) from financial_audit_entries" -c "select 'after: activity_log='||count(*) from activity_log" 2>&1 | Add-Content $state -Encoding utf8
"$((Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')) CLEANUP done" | Add-Content $log
Step 'iter2-final-concurrency-dir.txt' 'tests/Feature/Ledger/Concurrency by path on committed HEAD, audit at its default (off)' @() @('php','artisan','test','tests/Feature/Ledger/Concurrency')
Step 'iter2-final-full-suite-attempt1.txt' 'full backend suite on committed HEAD, attempt 1 of max 2 (same command as step 4)' @() @('vendor/bin/phpunit','--display-phpunit-notices')
"$((Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')) SEQUENCE DONE" | Add-Content $log
