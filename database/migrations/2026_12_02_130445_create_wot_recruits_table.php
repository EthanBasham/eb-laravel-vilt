<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruits as people rather than counts.
 *
 * wot_crew_recruits held one number per kind of recruit. That stopped being
 * enough once a recruit's role and where it came from mattered as well as
 * its training, so each recruit is now a row of its own, kept the way the
 * Battle Pass roster is — and the counts are converted rather than thrown away.
 *
 * The conversion, per kind:
 *
 *   zero_skill_commanders    zero-skills 1, Commander
 *   zero_skill_crew          zero-skills 1, any role
 *   boosted_1 … boosted_6    zero-skills 0, that many skills
 *   empty_novelty_crew       zero-skills 0, type novelty
 *   pending_zero_skill_crew  not converted: a recruit still being earned is
 *                            not one in the barracks, and the user chose to
 *                            drop them rather than carry them over as held
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('wot_recruits', function (Blueprint $table) {
            $table->id();

            $table->foreignId('wot_account_id')->constrained()->cascadeOnDelete();

            // Optional, unlike the Battle Pass roster: most recruits are
            // anonymous, and every one converted below arrives without a name.
            $table->string('name')->nullable();
            $table->string('nation')->nullable();
            $table->string('gender')->nullable();

            /*
             * How many steps of XP have been zeroed out, as on a crew member
             * (wot_crew_members.zero_skills): 0 for an ordinary recruit, 1 or 2
             * for a zero-skill one.
             */
            $table->unsignedTinyInteger('zero_skills')->default(0);

            $table->unsignedTinyInteger('skills')->default(1);

            // Null is "any role" — a recruit not yet committed to a seat.
            $table->string('crew_role')->nullable();

            /*
             * Where the recruit came from, a key from
             * config('wargaming.crew_recruit_types'): an ordinary recruit, a
             * novelty crew, a Battle Pass tanker, or a Twitch Con crew.
             */
            $table->string('type')->default('normal');

            $table->timestamps();

            $table->index('wot_account_id');
        });

        $this->convertCounts();

        Schema::dropIfExists('wot_crew_recruits');
    }

    /**
     * Reverse the migrations.
     *
     * Tallies the rows back into counts. Names, nations, genders, any role
     * other than a zero-skill commander's, and the difference between one and
     * two zero-skills have nowhere to go and are lost.
     */
    public function down(): void
    {
        Schema::create('wot_crew_recruits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wot_account_id')->constrained()->cascadeOnDelete();
            $table->string('recruit_key');
            $table->unsignedInteger('quantity')->default(0);
            $table->timestamps();
            $table->unique(['wot_account_id', 'recruit_key']);
        });

        $counts = [];

        foreach (DB::table('wot_recruits')->get() as $recruit) {
            $key = match (true) {
                $recruit->type === 'novelty' => 'empty_novelty_crew',
                $recruit->zero_skills > 0 && $recruit->crew_role === 'commander' => 'zero_skill_commanders',
                $recruit->zero_skills > 0 => 'zero_skill_crew',
                default => "boosted_{$recruit->skills}",
            };

            $counts[$recruit->wot_account_id][$key] = ($counts[$recruit->wot_account_id][$key] ?? 0) + 1;
        }

        $now = now();

        foreach ($counts as $accountId => $keys) {
            foreach ($keys as $key => $quantity) {
                DB::table('wot_crew_recruits')->insert([
                    'wot_account_id' => $accountId,
                    'recruit_key' => $key,
                    'quantity' => $quantity,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        Schema::dropIfExists('wot_recruits');
    }

    /**
     * One row per recruit counted, by the table in the class docblock.
     */
    private function convertCounts(): void
    {
        if (! Schema::hasTable('wot_crew_recruits')) {
            return;
        }

        $now = now();

        foreach (DB::table('wot_crew_recruits')->where('quantity', '>', 0)->get() as $count) {
            $recruit = match (true) {
                $count->recruit_key === 'zero_skill_commanders' => ['zero_skills' => 1, 'skills' => 1, 'crew_role' => 'commander', 'type' => 'normal'],
                $count->recruit_key === 'zero_skill_crew' => ['zero_skills' => 1, 'skills' => 1, 'crew_role' => null, 'type' => 'normal'],
                $count->recruit_key === 'empty_novelty_crew' => ['zero_skills' => 0, 'skills' => 1, 'crew_role' => null, 'type' => 'novelty'],
                (bool) preg_match('/^boosted_([1-6])$/', $count->recruit_key, $level) => ['zero_skills' => 0, 'skills' => (int) $level[1], 'crew_role' => null, 'type' => 'normal'],
                default => null,
            };

            if ($recruit === null) {
                continue;
            }

            $row = [
                'wot_account_id' => $count->wot_account_id,
                'gender' => 'male',
                ...$recruit,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            foreach (array_chunk(array_fill(0, (int) $count->quantity, $row), 200) as $chunk) {
                DB::table('wot_recruits')->insert($chunk);
            }
        }
    }
};
