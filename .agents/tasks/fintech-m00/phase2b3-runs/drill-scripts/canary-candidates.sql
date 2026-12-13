-- Phase 2B-3 D.1: READ-ONLY canary candidate listing (SELECT only). Opaque ids, no names, emails, addresses.
-- Criteria: internal staff/test wallets first (is_admin owner), low balance, owner has a single funded currency,
-- no pending legacy withdrawal, no open reconciliation case referencing the wallet, wallet active.
-- The owner picks the wallets; this list is input, not a selection.
with funded as (
    select user_id, count(*) filter (where balance > 0) as funded_currencies
    from wallets group by user_id
),
pending as (
    select user_id, currency_id, count(*) as n
    from withdraw_requests where status = 'pending' group by user_id, currency_id
),
cases as (
    select internal_ref, count(*) as n
    from reconciliation_cases
    where status not in ('resolved', 'auto_resolved', 'rejected')
    group by internal_ref
)
select w.id as wallet_id,
       w.user_id as owner_id,
       u.is_admin as owner_is_staff,
       c.code as currency,
       w.balance,
       w.status as wallet_status,
       coalesce(f.funded_currencies, 0) as owner_funded_currencies,
       coalesce(p.n, 0) as pending_legacy_withdrawals,
       coalesce(rc.n, 0) as open_reconciliation_cases,
       (w.status = 'active' and coalesce(p.n, 0) = 0 and coalesce(rc.n, 0) = 0 and coalesce(f.funded_currencies, 0) <= 1) as meets_hard_criteria
from wallets w
join users u on u.id = w.user_id
join currencies c on c.id = w.currency_id
left join funded f on f.user_id = w.user_id
left join pending p on p.user_id = w.user_id and p.currency_id = w.currency_id
left join cases rc on rc.internal_ref = 'wallet:' || w.id
order by meets_hard_criteria desc, owner_is_staff desc, w.balance asc, w.id;

select 'users' as t, count(*) from users
union all select 'wallets', count(*) from wallets
union all select 'pending withdrawals', count(*) from withdraw_requests where status = 'pending'
union all select 'open reconciliation cases', count(*) from reconciliation_cases where status not in ('resolved', 'auto_resolved', 'rejected');
