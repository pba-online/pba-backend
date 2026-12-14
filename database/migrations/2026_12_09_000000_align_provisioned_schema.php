<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('team_owner') && ! Schema::hasTable('team_owners')) {
            Schema::rename('team_owner', 'team_owners');
        }

        if (Schema::hasTable('team_owners')
            && Schema::hasColumn('team_owners', 'name')
            && ! Schema::hasColumn('team_owners', 'owner_name')) {
            Schema::table('team_owners', fn (Blueprint $table) => $table->renameColumn('name', 'owner_name'));
        }

        if (Schema::hasTable('venues')) {
            if (Schema::hasColumn('venues', 'name') && ! Schema::hasColumn('venues', 'homecourt')) {
                Schema::table('venues', fn (Blueprint $table) => $table->renameColumn('name', 'homecourt'));
            }
            if (! Schema::hasColumn('venues', 'team_id') && Schema::hasTable('teams')) {
                Schema::table('venues', fn (Blueprint $table) => $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete());
            }
        }

        if (Schema::hasTable('teams') && Schema::hasTable('venues') && Schema::hasColumn('teams', 'venue_id')) {
            DB::table('teams')
                ->whereNotNull('venue_id')
                ->orderBy('id')
                ->get(['id', 'venue_id'])
                ->each(function ($team): void {
                    DB::table('venues')
                        ->where('id', $team->venue_id)
                        ->whereNull('team_id')
                        ->update(['team_id' => $team->id]);
                });
        }

        if (Schema::hasTable('players')) {
            if (! Schema::hasColumn('players', 'player_types')) {
                Schema::table('players', fn (Blueprint $table) => $table->jsonb('player_types')->nullable());
            } else {
                Schema::table('players', fn (Blueprint $table) => $table->jsonb('player_types')->nullable()->change());
            }
        }

        if (Schema::hasTable('trades')) {
            Schema::table('trades', function (Blueprint $table): void {
                foreach (['side_a_total', 'side_b_total', 'salary_difference'] as $column) {
                    if (! Schema::hasColumn('trades', $column)) {
                        $table->bigInteger($column)->nullable();
                    } else {
                        $table->bigInteger($column)->nullable()->change();
                    }
                }
                if (! Schema::hasColumn('trades', 'admin_reason')) {
                    $table->text('admin_reason')->nullable();
                } else {
                    $table->text('admin_reason')->nullable()->change();
                }
            });
        }

        if (Schema::hasTable('trade_teams')) {
            Schema::table('trade_teams', function (Blueprint $table): void {
                if (! Schema::hasColumn('trade_teams', 'review_status')) {
                    $table->text('review_status')->default('pending');
                } else {
                    $table->text('review_status')->default('pending')->change();
                }
                if (! Schema::hasColumn('trade_teams', 'reviewed_at')) {
                    $table->timestampTz('reviewed_at')->nullable();
                } else {
                    $table->timestampTz('reviewed_at')->nullable()->change();
                }
            });
        }

        if (Schema::hasTable('notifications')) {
            if (Schema::hasColumn('notifications', 'user_id')) {
                DB::statement('ALTER TABLE notifications ALTER COLUMN user_id DROP NOT NULL');
            }
            if (! Schema::hasColumn('notifications', 'team_id') && Schema::hasTable('teams')) {
                Schema::table('notifications', fn (Blueprint $table) => $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete());
            }
            if (! Schema::hasColumn('notifications', 'trade_id') && Schema::hasTable('trades')) {
                Schema::table('notifications', fn (Blueprint $table) => $table->foreignId('trade_id')->nullable()->constrained('trades')->nullOnDelete());
            }
            $this->ensureForeignKey('notifications', 'team_id', 'teams', 'CASCADE');
            $this->ensureForeignKey('notifications', 'trade_id', 'trades', 'SET NULL');
        }

        if (Schema::hasTable('contracts')) {
            if (! Schema::hasColumn('contracts', 'signed_date')) {
                Schema::table('contracts', fn (Blueprint $table) => $table->date('signed_date')->nullable());
            } else {
                Schema::table('contracts', fn (Blueprint $table) => $table->date('signed_date')->nullable()->change());
            }
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            foreach ($this->laravelTables() as $table) {
                if (Schema::hasTable($table)) {
                    DB::statement('ALTER TABLE '.$this->wrappedTable($table).' ENABLE ROW LEVEL SECURITY');
                }
            }
        }
    }

    public function down(): void
    {
        // The schema is externally provisioned; rolling this migration back must not remove it.
    }

    private function ensureForeignKey(string $table, string $column, string $referencedTable, string $onDelete): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql'
            || ! Schema::hasTable($table)
            || ! Schema::hasTable($referencedTable)
            || ! Schema::hasColumn($table, $column)) {
            return;
        }

        $foreignKeyExists = DB::selectOne(
            'SELECT EXISTS (
                SELECT 1
                FROM pg_constraint c
                JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
                WHERE c.contype = ?
                    AND c.conrelid = to_regclass(?)
                    AND c.confrelid = to_regclass(?)
                    AND a.attname = ?
            ) AS present',
            ['f', $table, $referencedTable, $column]
        )->present;

        if (! $foreignKeyExists) {
            DB::statement(
                'ALTER TABLE '.$this->wrappedTable($table)
                .' ADD CONSTRAINT '.$this->wrappedTable($table.'_'.$column.'_foreign')
                .' FOREIGN KEY ('.$this->wrappedTable($column).') REFERENCES '
                .$this->wrappedTable($referencedTable).' (id) ON DELETE '.$onDelete
            );
        }
    }

    private function wrappedTable(string $name): string
    {
        return DB::connection()->getQueryGrammar()->wrapTable($name);
    }

    private function laravelTables(): array
    {
        return [
            'accounts',
            'awards',
            'cache',
            'cache_locks',
            'coach_ratings',
            'coaches',
            'conference',
            'conferences',
            'contract_years',
            'contracts',
            'draft_picks',
            'drafts',
            'divisions',
            'failed_jobs',
            'games',
            'job_batches',
            'jobs',
            'league_history',
            'migrations',
            'notifications',
            'password_reset_tokens',
            'personal_access_tokens',
            'playoff_games',
            'playoff_series',
            'playoffs',
            'players',
            'player_ratings',
            'seasons',
            'sessions',
            'standings',
            'team_coaches',
            'team_owners',
            'team_rosters',
            'teams',
            'trade_draft_picks',
            'trade_players',
            'trade_teams',
            'trades',
            'transaction_players',
            'transactions',
            'users',
            'venues',
        ];
    }
};
