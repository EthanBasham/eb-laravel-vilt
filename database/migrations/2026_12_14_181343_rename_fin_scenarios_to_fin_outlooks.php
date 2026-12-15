<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Projections & scenarios" become Outlooks: a named set of assumptions about
 * how each income, expense and holding moves from here on. The rows are kept
 * as they are; only the names change, so `Scenario` is free for what it will
 * mean next — a curveball (buy a house, have a kid) thrown at a plan.
 *
 * The tables, their `scenario_id` columns and every column pointing at them
 * are renamed. On Postgres the keys, unique indexes and id sequences are
 * renamed too, so nothing is left named for scenarios; SQLite (the tests)
 * keeps its index names, which nothing reads.
 */
return new class extends Migration
{
    /** @var array<string, string> Old table => new. */
    private const TABLES = [
        'fin_scenarios' => 'fin_outlooks',
        'fin_scenario_flows' => 'fin_outlook_flows',
        'fin_scenario_holdings' => 'fin_outlook_holdings',
    ];

    /** @var list<string> Tables whose `scenario_id` becomes `outlook_id`, by their new names. */
    private const POINTING = ['fin_outlook_flows', 'fin_outlook_holdings', 'fin_withdrawal_strategies', 'fin_conversion_report_entries'];

    /**
     * Postgres constraint names, old => new, by the table each is on once
     * renamed. Renaming a primary key or unique constraint renames its index.
     *
     * @var array<string, array<string, string>>
     */
    private const CONSTRAINTS = [
        'fin_outlooks' => [
            'fin_scenarios_pkey' => 'fin_outlooks_pkey',
            'fin_scenarios_user_id_foreign' => 'fin_outlooks_user_id_foreign',
        ],
        'fin_outlook_flows' => [
            'fin_scenario_flows_pkey' => 'fin_outlook_flows_pkey',
            'fin_scenario_flows_scenario_id_foreign' => 'fin_outlook_flows_outlook_id_foreign',
            'fin_scenario_flows_flow_id_foreign' => 'fin_outlook_flows_flow_id_foreign',
            'fin_scenario_flows_scenario_id_flow_id_unique' => 'fin_outlook_flows_outlook_id_flow_id_unique',
        ],
        'fin_outlook_holdings' => [
            'fin_scenario_holdings_pkey' => 'fin_outlook_holdings_pkey',
            'fin_scenario_holdings_scenario_id_foreign' => 'fin_outlook_holdings_outlook_id_foreign',
            'fin_scenario_holdings_holding_id_foreign' => 'fin_outlook_holdings_holding_id_foreign',
            'fin_scenario_holdings_scenario_id_holding_id_unique' => 'fin_outlook_holdings_outlook_id_holding_id_unique',
        ],
        'fin_withdrawal_strategies' => [
            'fin_withdrawal_strategies_scenario_id_foreign' => 'fin_withdrawal_strategies_outlook_id_foreign',
        ],
        'fin_conversion_report_entries' => [
            'fin_conversion_report_entries_scenario_id_foreign' => 'fin_conversion_report_entries_outlook_id_foreign',
        ],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (self::TABLES as $from => $to) {
            Schema::rename($from, $to);
        }

        foreach (self::POINTING as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->renameColumn('scenario_id', 'outlook_id'));
        }

        $this->renamePostgresNames(self::CONSTRAINTS, self::TABLES, forward: true);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->renamePostgresNames(self::CONSTRAINTS, self::TABLES, forward: false);

        foreach (self::POINTING as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->renameColumn('outlook_id', 'scenario_id'));
        }

        foreach (array_flip(self::TABLES) as $from => $to) {
            Schema::rename($from, $to);
        }
    }

    /**
     * Constraints and id sequences, renamed one way or the other. Postgres
     * only: they are created with the table's name in them, and a table
     * rename leaves them as they were.
     *
     * @param  array<string, array<string, string>>  $constraints
     * @param  array<string, string>  $tables
     */
    private function renamePostgresNames(array $constraints, array $tables, bool $forward): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($constraints as $table => $names) {
            // Down runs before the tables get their old names back.
            foreach ($names as $old => $new) {
                [$from, $to] = $forward ? [$old, $new] : [$new, $old];
                DB::statement("ALTER TABLE {$table} RENAME CONSTRAINT {$from} TO {$to}");
            }
        }

        foreach ($tables as $old => $new) {
            [$from, $to] = $forward ? [$old, $new] : [$new, $old];
            DB::statement("ALTER SEQUENCE {$from}_id_seq RENAME TO {$to}_id_seq");
        }
    }
};
