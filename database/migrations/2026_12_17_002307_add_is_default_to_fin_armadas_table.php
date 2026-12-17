<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The armada a new holding, flotilla or income or expense starts in when the
 * form is opened from anywhere but an armada's own page. At most one of a
 * user's armadas is the default; Armada::revise() keeps it that way.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_armadas', function (Blueprint $table) {
            $table->boolean('is_default')->default(false)->after('description');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_armadas', function (Blueprint $table) {
            $table->dropColumn('is_default');
        });
    }
};
