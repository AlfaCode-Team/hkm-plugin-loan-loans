# Changelog

## 1.1.0 — 2026-12-09
### Added — v1's `period` window and `search` on the loan list

- `GET /api/loans` takes `period`: `today`, `week`, `month` or `all` (the default),
  matched on `given_date` in Kampala days. `week` runs from Monday with no upper
  bound, as v1 does. An unknown value is refused.
- A `from`/`to` range wins over `period`, as in v1.
- `search` is v1's name for `q`. When both arrive, a non-blank `q` wins.
- `loanStatus`, `district` and `sortBy` do not apply here: v1's loan list has none of
  them. Its status filter is the existing `status` key.

### Added — search and a given-date range on the loan list

- `GET /api/loans` takes `q`: a free-text term matched, case-insensitively, against
  the customer's name and the loan number. `%` and `_` are matched literally.
- `from` and `to`: an inclusive `given_date` range, `YYYY-MM-DD`. A malformed date,
  or a `to` before `from`, is refused rather than dropped.
- Existing keys (`status`, `branch_id`, `field_officer_id`, `customer_id`,
  `overdue`, `page`, `per_page`) are unchanged and combine with the new ones.

### Added — a loan quote, before any loan exists

- `POST /api/loans/quote` (`loans.quote`): given `loan_amount`, `interest_rate`,
  `payment_type`, `number_of_payments` and `given_date` (plus optional
  `office_charge` and `total_to_be_paid`), returns the full instalment schedule,
  the interest and the total repayable. An officer can show a customer what a loan
  will cost before committing to it.
- It writes NOTHING: no row, no timeline event, no sync revision, and no loan id
  is consumed. Quoting twice leaves the next real loan with the first id.
- The arithmetic is not a second implementation. The schedule builder was lifted out
  of `create()` into `Domain\Services\LoanPlanner`, and both call it — a quote that
  computed the schedule its own way would show a customer figures the loan would then
  not honour. A test asserts the quoted schedule is identical, line by line, to the
  one `create()` produces for the same inputs.

### Changed — the server owns the loan ledger

- The payments ledger is now computed on the server. `LoanServiceContract` gains
  `accruePenalties(loanId, asOf?)`, `applyPayment(loanId, payment)` and
  `reversePayment(loanId, payment)`. Each runs in one transaction under the
  revision lock and writes every changed row with its `rev`.
  - `POST /api/loans/{id}/penalties/accrue` is routed (`loans.penalties.accrue`).
  - `applyPayment` and `reversePayment` are deliberately NOT routed. They move money,
    and the owning payment row has to be written with them. The payments module calls
    them in process.
- Late fees follow ONE rule. `penalty_type` (`fixed` | `percentage`) decides what
  `late_payment_penalty` means: the RATE for a percentage, the AMOUNT for a fixed fee.
  Nothing pre-multiplies it. This is the fix for the 250x overcharge (a 5% fee on a
  100,000 instalment accrued 25,000,000 because the wizard stored 25,000 as a percent).
- The fee cap is an integer UGX column, `penalty_cap`. It is never parsed from a string.
  A cap that is not a plain whole number refuses the fee; it does not lift the cap.
- Fees accrue once per missed instalment (`once`) or once per late day after grace
  (`daily`). Accrual charges only the difference from `penalty_units`, so it is
  idempotent. Grace delays the fee, never the `late` status.
- A payment settles the late fee first, then the schedule, oldest instalment first. A
  reversal returns money newest instalment first. Overpayment is refused with a
  sentence naming the most that can be taken. Floats are refused, never truncated.
- `loans.status` is derived from the schedule. `late` means an unpaid instalment is past
  due. It is no longer set by pressing a button. Every status change leaves a timeline line.
- Legacy rows (`penalty_terms_version` = 1) keep their old pair and are read as written.
  A legacy percentage fee is UNTRUSTED: no fee accrues on it, and the loan is flagged
  for review once.

### Added

- Migration `2026_11_15_000002_add_penalty_terms`: `loans.penalty_terms_version`,
  `penalty_type`, `penalty_cadence`, `penalty_grace_days`, `penalty_cap`, and
  `loan_installments.penalty_units`. Additive only.
- `Domain/ValueObjects/PenaltyType`, `PenaltyCadence`, `PenaltyTerms`;
  `Domain/Services/PenaltyAccrual`, `PaymentAllocation`, `LoanStatusRule`, pure and
  database-free.
- `Application/Services/LoanLedger`, which the contract methods delegate to.
- The position now also reports `penaltyType`, `penaltyCap`, `penaltyTermsTrusted` and
  `penaltyUntrustedBecause`.

- Four read models that the v1 app's collection workflow depends on, published
  on `LoanServiceContract` and routed in `module.json`:
  - `installments(loanId)` — `GET /api/loans/{id}/installments`. The schedule,
    camelCase, with each line's status DERIVED from `paid_amount` and `due_date`
    (`paid`, `partial`, `overdue`, `unpaid`). The stored `status` column is not
    read: it defaults to `unpaid` and was never written as `partial`.
  - `timeline(loanId)` — `GET /api/loans/{id}/timeline`. The event ledger,
    newest first.
  - `position(loanId)` — `GET /api/loans/{id}/position`. What is due now, what
    is overdue, the unpaid late fee, and `suggestedPayment`. That figure is the
    unpaid due instalments plus the unpaid fee, the same per-loan total the
    reports plugin's collection list uses. A loan the list would not show
    suggests 0. `upcomingAmount` offers the next instalment when nothing is due
    yet, and is not part of `suggestedPayment`.
  - `eligibility(input)` — `GET /api/loans/eligibility?customer_id=&amount=`.
    The loan-side verdict only: `canBorrow` is false while the customer has an
    active or late loan. The cash drawer is not visible to this module, so the
    payload says `cashChecked: false`.
- `Domain/Services/InstalmentStatus` and `Domain/Services/RepaymentPosition`,
  pure functions over the loan and schedule rows, so the position rules run
  without a database.

### Tests

- Read-model coverage: the derivation rules, the strict overdue boundary, a
  part-paid line, newest-first timeline, the list-and-prefill agreement, the
  eligibility verdict, and refusal of tombstoned and unknown loans. Every route
  in `module.json` is checked to name a public controller method.

- Pin what `SqlDialect` compiles for all four drivers the kernel supports.
  MySQL, PostgreSQL and SQLite are reachable from a developer machine and the
  rest of this suite runs real SQL against them; SQL Server has no native macOS
  build, so its branch previously shipped written but never executed. Asserting
  the text is not the same as proving a server accepts it and is not offered as
  that — but it does catch a swapped argument, a dropped keyword or a lock hint
  that silently became an empty string. The paging case is the sharp one:
  `LIMIT` takes the count first and `OFFSET … FETCH NEXT` takes the offset
  first, so copying the argument order across compiles to valid SQL that
  returns the wrong page.
- The test harness no longer leaks a database when a migration fails. Between
  `CREATE DATABASE` and the end of `provision()` a throw meant the method never
  returned, so no test ever held the handle `destroy()` is called on and the
  database stayed on the server. Thirty-nine had accumulated across two servers
  this way. The created name is now dropped on the way out and the original
  error re-thrown untouched; the cleanup identifies the database positively,
  from the name this scope minted, rather than matching a pattern.

## 1.0.1 — 2026-11-14

- Remove `.git-msg`, a commit-message scratch file that was staged into the
  first commit and so shipped inside v1.0.0. No code change.

## 1.0.0 — 2026-11-14

First release. Extracted from the akasente project, where it was developed as a
local plugin, into a repository of its own so it can be versioned and installed
like any other HKM plugin.

- Solves `loans.management`, owning 3 tables
  (`loans`, `loan_installments`, `loan_timeline`) and shipping their migrations.
- Portable across all four databases the kernel supports: MySQL, PostgreSQL,
  SQLite and SQL Server. Paging and row locking go through `SqlDialect` rather
  than being written once in whichever dialect the author had to hand; booleans
  are bound rather than written as integer literals; no statement repeats a
  named placeholder.
- Verified green on SQLite, MariaDB 13.0.2 and PostgreSQL 18.7. **SQL Server is
  written for but untested** — the development machine has no `pdo_sqlsrv` and
  no server to reach.
