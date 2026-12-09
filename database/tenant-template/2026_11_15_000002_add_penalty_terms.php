<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * Loans — explicit, typed late-fee terms, and the per-instalment fee watermark. (TENANT)
 *
 * WHY THE OLD PAIR IS BEING REPLACED
 * ----------------------------------
 * v1 stored a late fee in two places that disagreed about what they meant:
 *
 *   - `loans.late_payment_penalty` (an integer) was documented nowhere. The
 *     Give-Loan wizard filled it with the fee AMOUNT, already multiplied out:
 *     round(principal * pct / 100).
 *   - `loans.late_penalty_config` (JSON) said `type: 'percentage'`, and the
 *     accrual engine then treated `late_payment_penalty` as a PERCENT, and
 *     multiplied it by the instalment again.
 *
 * So the same number was an amount in one place and a rate in the other. Worked
 * example: a 500,000 loan at 5% stores 25,000 in `late_payment_penalty`. Accrual
 * reads that as a 25,000% rate on a 100,000 instalment and charges
 * 100,000 * 25,000 / 100 = 25,000,000 UGX per unit, which is 250 times the
 * instalment. The only guard was a cap parsed from digits, so "50.000" became 50
 * and "1.5.5" became NaN, which disabled the cap altogether.
 *
 * THE RULE NOW
 * ------------
 * ONE number, ONE meaning, decided by `penalty_type`:
 *
 *   penalty_type = 'percentage'  ->  late_payment_penalty is the RATE, a whole
 *                                    percent 0..100, applied to the instalment
 *   penalty_type = 'fixed'       ->  late_payment_penalty is the AMOUNT, whole UGX
 *
 * Nothing pre-multiplies it. The cap is `penalty_cap`, a whole-UGX integer column,
 * never a parsed string. NULL means uncapped.
 *
 * LEGACY ROWS
 * -----------
 * `penalty_terms_version` defaults to 1 for EVERY existing row, which means "the
 * old pair, read as it was written". The typed columns are NULL on those rows and
 * stay NULL: nothing backfills them, because the old `late_payment_penalty` cannot
 * be reinterpreted safely from the row alone. Rows written by the new code carry
 * version 2. The server reads a version-1 percentage as UNTRUSTED and accrues no
 * fee on it; a version-1 fixed fee is read as the amount it was written as.
 *
 * `loan_installments.penalty_units` is the fee watermark: the number of late units
 * already billed on that instalment. Accrual charges only the difference, which is
 * what makes running it twice on one day charge once. Legacy `penalty_applied`
 * still counts as at least one billed unit, so a v1 loan is not billed twice.
 *
 * Additive only. The create-loans migration is applied on live databases and is
 * never edited.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('loans')) {
            $schema->table('loans', static function ($t) use ($schema) {
                if (!$schema->hasColumn('loans', 'penalty_terms_version')) {
                    $t->unsignedInteger('penalty_terms_version')->default(1)
                        ->comment('1 = legacy late_payment_penalty + late_penalty_config, read as written; 2 = typed terms below');
                }
                if (!$schema->hasColumn('loans', 'penalty_type')) {
                    $t->string('penalty_type', 16)->nullable()
                        ->comment('v2 only: fixed | percentage. Decides what late_payment_penalty means');
                }
                if (!$schema->hasColumn('loans', 'penalty_cadence')) {
                    $t->string('penalty_cadence', 16)->nullable()
                        ->comment('v2 only: once (one fee per missed instalment) | daily (one fee per late day after grace)');
                }
                if (!$schema->hasColumn('loans', 'penalty_grace_days')) {
                    $t->unsignedInteger('penalty_grace_days')->nullable()
                        ->comment('v2 only: days after due before the first fee. Delays the FEE, never the late STATUS');
                }
                if (!$schema->hasColumn('loans', 'penalty_cap')) {
                    $t->unsignedBigInteger('penalty_cap')->nullable()
                        ->comment('v2 only: whole UGX, the most fees may ever total on this loan. NULL = uncapped');
                }
            });
        }

        if ($schema->hasTable('loan_installments')) {
            $schema->table('loan_installments', static function ($t) use ($schema) {
                if (!$schema->hasColumn('loan_installments', 'penalty_units')) {
                    $t->unsignedInteger('penalty_units')->default(0)
                        ->comment('late units already billed on this instalment (days for daily, 1 for once); the accrual watermark');
                }
            });
        }
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('loan_installments') && $schema->hasColumn('loan_installments', 'penalty_units')) {
            $schema->table('loan_installments', static function ($t) {
                $t->dropColumn('penalty_units');
            });
        }

        if ($schema->hasTable('loans')) {
            $schema->table('loans', static function ($t) use ($schema) {
                foreach (['penalty_cap', 'penalty_grace_days', 'penalty_cadence', 'penalty_type', 'penalty_terms_version'] as $column) {
                    if ($schema->hasColumn('loans', $column)) {
                        $t->dropColumn($column);
                    }
                }
            });
        }
    }
};
