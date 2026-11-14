# hkm-plugin-loan-loans

An [HKM Kernel](https://github.com/AlfaCode-Team/hkm-kernel) plugin providing
**`loans.management`** — part of the **akasente** loan-management set.

Loans, their instalment schedule and their timeline. Giving a loan writes the plan; the balance figures on a loan belong to the payments ledger and are returned as stored. Every write takes a sync revision so handsets receive it.

## Install

```bash
hkm plugins install https://github.com/AlfaCode-Team/hkm-plugin-loan-loans.git
hkm plugins enable loan-loans
```

It installs as `plugins/LoanLoans` with the namespace `Plugins\LoanLoans\`, because
`hkm` takes the folder from `module.json`'s `name`, not from the repository.

## What it owns

Tables, shipped as `database/tenant-template/` migrations and published into a
project on enable:

- `loans`
- `loan_installments`
- `loan_timeline`

Requires the domains: `database.management`, `sync.offline`

Publishes:

- `Plugins\LoanLoans\API\Contracts\LoanServiceContract`

## Routes

| Route | Name |
|---|---|
| `GET /api/loans` | `loans.index` |
| `POST /api/loans` | `loans.store` |
| `GET /api/loans/{id:num}` | `loans.show` |
| `PUT /api/loans/{id:num}` | `loans.update` |
| `DELETE /api/loans/{id:num}` | `loans.destroy` |
| `POST /api/loans/{id:num}/late` | `loans.late` |
| `POST /api/loans/{id:num}/cure` | `loans.cure` |
| `POST /api/loans/{id:num}/paid` | `loans.paid` |
| `POST /api/loans/{id:num}/close` | `loans.close` |
| `POST /api/loans/{id:num}/review` | `loans.review` |
| `POST /api/loans/{id:num}/review/clear` | `loans.review.clear` |

## Every write takes a sync revision

Each row carries `rev`, `device_id`, `created_at`, `updated_at` and
`deleted_at`. `rev` comes from `sync.offline`'s counter and is the cursor a
handset pulls against; a delete is a tombstone, never a `DELETE`. Ids are
client-minted from a claimed shard, so a phone with no signal can create a row
that will never collide with one the server made.

## Tests

```bash
HKM_KERNEL_PATH=/path/to/hkm-kernel phpunit
```

Check these out beside this repository (or install them) before running the suite: `hkm-plugin-database`, `hkm-plugin-loan-sync`.

The suite migrates the real tenant template into a throwaway database and
drives the real adapter against it. `HKM_TEST_DB` picks which database that is:

```bash
phpunit                                                  # SQLite (default, no server)
HKM_TEST_DB=mysql  HKM_TEST_DB_USERNAME=root  phpunit
HKM_TEST_DB=pgsql  HKM_TEST_DB_PORT=5432      phpunit
HKM_TEST_DB=sqlsrv HKM_TEST_DB_USERNAME=sa    phpunit
```

The account needs permission to CREATE DATABASE; each run provisions
`hkm_test_<suite>_<random>` and drops it in teardown.

**Run at least one non-SQLite driver before believing a green suite.** SQLite
has no strict mode, no real column types, it tolerates a named placeholder used
twice, and it serialises writers for free — so it hides the whole class of
defect this code is most likely to have.

## Licence

MIT. See [LICENSE](LICENSE).
