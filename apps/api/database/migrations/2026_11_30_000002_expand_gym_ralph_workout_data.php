<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            $table->foreignId('workout_template_id')->nullable()->after('journal_id')->constrained()->nullOnDelete();
            $table->time('started_at')->nullable()->after('date');
            $table->time('finished_at')->nullable()->after('started_at');
            $table->unsignedInteger('duration_seconds')->nullable()->after('finished_at');
            $table->string('timezone', 64)->nullable()->after('duration_seconds');
            $table->string('training_phase', 100)->nullable()->after('timezone');
            $table->string('status', 32)->default('completed')->after('training_phase');
            $table->text('notes')->nullable()->after('status');
            $table->text('recovery_observations')->nullable()->after('notes');
            $table->unsignedTinyInteger('energy_level')->nullable()->after('recovery_observations');
            $table->unsignedTinyInteger('difficulty')->nullable()->after('energy_level');
            $table->string('source', 64)->default('nextrep')->after('difficulty');
        });

        Schema::table('workout_entries', function (Blueprint $table) {
            $table->unsignedInteger('position')->nullable()->after('exercise_id');
        });

        Schema::create('workout_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workout_entry_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('set_number');
            $table->decimal('weight', 8, 2)->nullable();
            $table->string('weight_unit', 12)->default('kg');
            $table->string('weight_convention', 32)->nullable();
            $table->unsignedInteger('repetitions')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->decimal('distance', 10, 2)->nullable();
            $table->string('distance_unit', 12)->nullable();
            $table->string('side', 16)->nullable();
            $table->string('set_type', 24)->default('working');
            $table->decimal('rpe', 3, 1)->nullable();
            $table->decimal('rir', 3, 1)->nullable();
            $table->unsignedInteger('rest_seconds')->nullable();
            $table->string('tempo', 32)->nullable();
            $table->unsignedInteger('failed_repetitions')->default(0);
            $table->unsignedInteger('partial_repetitions')->default(0);
            $table->string('termination_reason')->nullable();
            $table->text('range_of_motion_notes')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['workout_entry_id', 'set_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workout_sets');
        Schema::table('workout_entries', fn (Blueprint $table) => $table->dropColumn('position'));
        Schema::table('workouts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workout_template_id');
            $table->dropColumn([
                'started_at', 'finished_at', 'duration_seconds', 'timezone', 'training_phase',
                'status', 'notes', 'recovery_observations', 'energy_level', 'difficulty', 'source',
            ]);
        });
    }
};
