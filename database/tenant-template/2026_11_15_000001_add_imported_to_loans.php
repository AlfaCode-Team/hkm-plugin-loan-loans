<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * Loans — `loans.imported`: was this loan LENT by this business, or merely
 * written down as already owed? (TENANT)
 *
 * An owner joining the product already has a book: loans handed out in cash,
 * on paper, before the app existed. Those are entered so the client's balance
 * and history are right — and entering them must NOT claim the business paid
 * that money out today. Without this flag, the day a business onboards, every
 * cash report shows a disbursement spike of the entire historical book, the
 * drawer reconciles to a loss of the same size, and the lending guard refuses
 * new loans because the till looks empty.
 *
 * So the rule, which is v1's and is reinstated here: an imported loan is
 * EXCLUDED from every CASH figure (what was lent out, office charges taken,
 * the drawer) and INCLUDED in every BALANCE and HISTORY figure (what is owed,
 * the portfolio, a client's statement). Money that never crossed this
 * business's desk is not income; the client still owes it.
 *
 * `false` for every existing row, which is the safe direction: a real
 * disbursement wrongly marked imported would silently vanish from the cash
 * reports, while an import wrongly marked real is visible as a spike on the
 * day it was entered.
 *
 * NO INDEX, deliberately. A boolean has two values, so an index on it alone
 * cannot narrow a scan usefully; the reports that filter on it are already
 * reaching through `given_date` or `branch_id`, and this is a cheap residual
 * predicate on top. An index here would cost memory on every write to buy
 * nothing.
 *
 * Added as its OWN migration rather than edited into
 * 2026_11_13_000004_create_loans.php, because that one has already run
 * against live tenant databases and an applied migration is immutable.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('loans')) {
            return;
        }

        $schema->table('loans', static function ($t) use ($schema) {
            if (!$schema->hasColumn('loans', 'imported')) {
                $t->boolean('imported')->default(false)
                    ->comment('true = a pre-existing loan entered for its balance; excluded from all CASH reports');
            }
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('loans')) {
            return;
        }

        $schema->table('loans', static function ($t) use ($schema) {
            if ($schema->hasColumn('loans', 'imported')) {
                $t->dropColumn('imported');
            }
        });
    }
};
