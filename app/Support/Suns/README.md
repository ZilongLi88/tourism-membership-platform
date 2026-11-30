# S3 integration boundary

`LittleSunService` exposes only balance, original Own/Referral posting, explicit redemption/allocation, and explicit Sun Return. No adjustment or generic credit/debit API exists.

Posting and redemption require a live S0 `TransactionScope`, a `FinancialLockSet` acquired through `FinancialContext::lockSet`, and `OperationIds` retained outside the owner's retry closure. Discover **all** Bookings, affected owners and referral roots before acquiring the context. Reuse that context for multiple collaborators; do not acquire late Customers. Source guards acquire protected immutable financial locks through existing approved PostgreSQL functions.

`SunAuthority` is a trusted application boundary for checking independently established, source-specific spending authority and referral activation/evidence. It is **not** a request DTO or an approval workflow. A verifier must validate the operation's actor and exact canonical subject under locks, including the specific owner/beneficiaries/quantities or referral event, and reject missing, revoked, unsupported or mismatched evidence. An Admin role, account balance or boolean cannot stand in for this evidence.

S3 originally bound `UnavailableSunAuthority`. Approved S4 now binds the referral-only `ReferralSunAuthority`: it requires trusted activation/approval configuration and exact persisted referral source evidence. Spending still refuses with `policy_pending`; no production approval is supplied by the binding. S3 integration fixtures remain test-only. See `../Referrals/README.md` for the S4 integration contract. Existing receipt/refund operations do not confer spending or activation authority.

Own posting reads the confirmed persisted Participant decision and factual dates; Referral posting reads the persisted event and additionally requires verified enablement. Both check the frozen rates and amounts rather than selecting a current rate. Their return values are provisional until the caller commits all required source/bonus/settlement outputs. No source eligibility, first bonus or membership transition is created by the ledger service.

Redemption preserves supplied price snapshots and writes only debit/allocation effects and reconciled Participant allocation totals. It does not calculate a cash-price formula or payment attribution. Retry uses the original value/version. Balance is ledger SUM only; allocations and returns are not added a second time.

`returnSuns` owns its transaction and must not be nested. Use the original allocation and canonical cancellation operation/audit. New decisions require the ordinary pre-departure boundary; an existing valid approved unfinished decision can resume without replacing its immutable confirmation. All statuses continue to reserve their approved quantity. Successful return and its ledger output commit together. Optional cash linkage must match the Participant/Booking, but cash success is not required. The original value/version is preserved and optional NZD display is left NULL.

Authorization rules, automatic selection, adjustments, pricing, eligibility, reservation release and P01/P02 remain outside these contracts. External notification delivery is not performed here.
