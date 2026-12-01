<?php

use App\Actions\WorkoutSets\BackfillLegacyWorkoutSets;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workout_sets', function (Blueprint $table) {
            $table->boolean('legacy_grouped')->default(false)->after('notes');
        });

        app(BackfillLegacyWorkoutSets::class)->handle();
    }

    public function down(): void
    {
        DB::table('workout_sets')->where('legacy_grouped', true)->delete();

        Schema::table('workout_sets', function (Blueprint $table) {
            $table->dropColumn('legacy_grouped');
        });
    }
};
