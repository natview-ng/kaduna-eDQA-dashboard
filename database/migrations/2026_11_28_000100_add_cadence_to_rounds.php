<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * D-102: monthly and quarterly eDQA are independent exercises, run by different people, each with
 * its own rounds. A round is now quarterly (one per year and quarter, as before) or monthly (one
 * per year and month). A monthly round keeps the quarter its month falls in, so ordering and
 * labels still work from (year, quarter). Every existing round becomes quarterly.
 *
 * The unique (year, quarter) becomes a partial index over quarterly rounds under the same name,
 * so the old guarantee and its error stay as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE rounds ADD COLUMN cadence varchar(16) NOT NULL DEFAULT 'quarterly'");
        DB::statement('ALTER TABLE rounds ADD COLUMN month smallint NULL');
        DB::statement("ALTER TABLE rounds ADD CONSTRAINT rounds_cadence_valid CHECK (cadence IN ('quarterly', 'monthly'))");
        // A month exactly when monthly, and then one inside the round's quarter. Written so it is
        // never NULL (a NULL check passes), and so an unknown cadence trips rounds_cadence_valid.
        DB::statement(<<<'SQL'
            ALTER TABLE rounds ADD CONSTRAINT rounds_cadence_month_valid CHECK (
                (cadence = 'monthly') = (month IS NOT NULL)
                AND (month IS NULL OR (month BETWEEN 1 AND 12 AND quarter = (month - 1) / 3 + 1))
            )
            SQL);

        DB::statement('ALTER TABLE rounds DROP CONSTRAINT rounds_year_quarter_unique');
        DB::statement("CREATE UNIQUE INDEX rounds_year_quarter_unique ON rounds (year, quarter) WHERE cadence = 'quarterly'");
        DB::statement("CREATE UNIQUE INDEX rounds_monthly_year_month_unique ON rounds (year, month) WHERE cadence = 'monthly'");
    }

    public function down(): void
    {
        // Monthly rounds have nowhere to go in the old shape; refuse rather than delete them.
        if (DB::table('rounds')->where('cadence', 'monthly')->exists()) {
            throw new RuntimeException('Monthly rounds exist (D-102). Remove them deliberately before rolling this migration back.');
        }

        DB::statement('DROP INDEX rounds_monthly_year_month_unique');
        DB::statement('DROP INDEX rounds_year_quarter_unique');
        DB::statement('ALTER TABLE rounds ADD CONSTRAINT rounds_year_quarter_unique UNIQUE (year, quarter)');
        DB::statement('ALTER TABLE rounds DROP CONSTRAINT rounds_cadence_month_valid');
        DB::statement('ALTER TABLE rounds DROP CONSTRAINT rounds_cadence_valid');
        DB::statement('ALTER TABLE rounds DROP COLUMN month');
        DB::statement('ALTER TABLE rounds DROP COLUMN cadence');
    }
};
