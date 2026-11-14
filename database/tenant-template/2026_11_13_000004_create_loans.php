<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Loans, their schedule, and their history.
 *
 * Every money column is an INTEGER of UGX — the currency has no sub-unit in
 * practice and a float would be wrong whatever the currency.
 *
 * Two figures on a loan look redundant and are not:
 *   - `paid_so_far` / `loan_balance` are the SCHEDULE's view, maintained by the
 *     allocation that decides which instalments a payment landed on.
 *   - the LEDGER's view is the sum of the payment rows, recomputed by the
 *     reconciler.
 * Where the two disagree the loan is flagged `needs_review` and a row goes to
 * `reconciliations` for a person. Silently picking a winner is how somebody's
 * money disappears.
 *
 * Penalties sit OUTSIDE `loan_balance` and are collected FIRST: every payment
 * settles the outstanding fee before any money reaches the schedule.
 */
/**
 * JSON-SHAPED COLUMNS ARE `longText`, NOT `json`, ON PURPOSE.
 *
 * The kernel supports MySQL, PostgreSQL, SQLite and SQL Server, and a `json`
 * column means a different thing on each: MySQL and PostgreSQL REFUSE a value
 * that does not parse, SQLite stores whatever it is handed, and SQL Server has
 * no JSON type at all (it compiles to NVARCHAR(MAX) and validates nothing). So
 * `json` would give this application three different behaviours depending on
 * where it was deployed.
 *
 * It is the permissive one that is correct here. These columns carry what v1
 * and the Firestore import hand over, and some of that does not parse — the
 * Customers suite pins the behaviour the app must have when it meets a blob it
 * cannot read: keep it, show what can be shown, and never silently discard it.
 * A column that rejects the row instead would fail the import, which is the
 * one outcome with no recovery.
 *
 * `longText` holds the same 4GB on MySQL that `json` did, and reads the same
 * on all four. Nothing queries these server-side; every one of them is decoded
 * in PHP.
 */
return new class implements MigrationInterface {

    public function up($schema): void
    {
        $schema->create('loans', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();          // client-minted
            $table->string('loan_number', 40);                    // printed: LN-16-000123
            $table->unsignedBigInteger('customer_id');
            $table->string('customer_name', 240);                 // denormalised for receipts
            $table->unsignedBigInteger('branch_id')->nullable();

            $table->unsignedBigInteger('loan_amount');            // principal
            $table->unsignedBigInteger('amount_given')->nullable(); // principal − office charge
            $table->unsignedBigInteger('total_to_be_paid');       // principal + interest
            $table->unsignedBigInteger('paid_so_far')->default(0);
            $table->unsignedBigInteger('loan_balance')->default(0);
            $table->decimal('interest_rate', 6, 3)->default(0);   // percent

            $table->string('payment_type', 16);                   // daily | weekly | monthly
            $table->unsignedInteger('number_of_payments');
            $table->unsignedInteger('paid_installments')->default(0);
            $table->unsignedBigInteger('next_installment_amount')->nullable();

            $table->string('status', 16)->default('active');      // active | late | paid | closed
            $table->date('given_date');
            $table->date('due_date');                             // the whole loan's end — never moved
            $table->date('next_due_date')->nullable();            // derived; moves with payments
            $table->unsignedInteger('days_overdue')->nullable();

            // Charges, as agreed on the loan's own terms. The flat figures are
            // for display; the configs are what accrual honours, so the
            // agreement the customer signed and what the app charges are the
            // same thing.
            $table->unsignedBigInteger('office_charge')->default(0);
            $table->longText('office_charge_config')->nullable();
            $table->unsignedBigInteger('late_payment_penalty')->default(0);
            $table->longText('late_penalty_config')->nullable();      // {graceDays, kind, cadence, cap}
            $table->unsignedBigInteger('penalty_charged')->default(0);
            $table->unsignedBigInteger('penalty_paid')->default(0);

            // Who collects it on the route. NOT who paid the cash out —
            // `given_by` is that, captured at disbursement and never rewritten,
            // because reassigning a loan must not change a receipt the customer
            // is already holding.
            $table->unsignedBigInteger('field_officer_id')->nullable();
            $table->string('field_officer_name', 240)->nullable();
            $table->string('given_by', 240)->nullable();

            $table->string('loan_product', 120)->nullable();
            $table->string('loan_purpose', 255)->nullable();
            $table->text('notes')->nullable();

            $table->longText('security')->nullable();                 // {type, description, estimatedValue, photo}
            $table->boolean('agreement_uploaded')->default(false);
            $table->string('agreement_path', 255)->nullable();
            $table->longText('signatures')->nullable();               // {borrower, loanOfficer, manager} — photos

            // Set when the ledger and the schedule disagree. A human clears it.
            $table->boolean('needs_review')->default(false);

            $table->unsignedBigInteger('rev')->default(0);
            $table->string('device_id', 64)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->dateTime('deleted_at')->nullable();

            $table->index(['rev'], 'idx_loans_rev');
            $table->index(['customer_id'], 'idx_loans_customer');
            $table->index(['status', 'next_due_date'], 'idx_loans_status_due');
            $table->index(['field_officer_id', 'status'], 'idx_loans_officer');
            $table->index(['branch_id'], 'idx_loans_branch');
            $table->index(['given_date'], 'idx_loans_given');
            $table->unique(['loan_number'], 'uq_loans_number');
        });

        $schema->create('loan_installments', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();          // client-minted
            $table->unsignedBigInteger('loan_id');
            $table->unsignedInteger('installment_number');
            $table->date('due_date');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('paid_amount')->default(0); // below `amount` = part paid
            $table->string('status', 16)->default('unpaid');       // unpaid | partial | paid
            $table->date('paid_date')->nullable();

            // Charged once per missed instalment, so clearing arrears never
            // erases a fee already incurred.
            $table->boolean('penalty_applied')->default(false);

            $table->unsignedBigInteger('rev')->default(0);
            $table->string('device_id', 64)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->dateTime('deleted_at')->nullable();

            $table->index(['rev'], 'idx_inst_rev');
            $table->index(['loan_id', 'installment_number'], 'idx_inst_loan_no');
            $table->index(['due_date', 'status'], 'idx_inst_due_status');
        });

        // Append-only: a loan's own record of where its money went. Nothing is
        // edited silently — a correction appends an event.
        $schema->create('loan_timeline', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();          // client-minted
            $table->unsignedBigInteger('loan_id');
            $table->string('event_type', 32);                     // loan_given | payment_received | …
            $table->dateTime('event_date');
            $table->string('description', 500);
            $table->unsignedBigInteger('amount')->nullable();
            $table->unsignedBigInteger('balance_after')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();

            $table->unsignedBigInteger('rev')->default(0);
            $table->string('device_id', 64)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->dateTime('deleted_at')->nullable();

            $table->index(['rev'], 'idx_timeline_rev');
            $table->index(['loan_id', 'event_date'], 'idx_timeline_loan');
        });
    }

    public function down($schema): void
    {
        $schema->dropIfExists('loan_timeline');
        $schema->dropIfExists('loan_installments');
        $schema->dropIfExists('loans');
    }
};
