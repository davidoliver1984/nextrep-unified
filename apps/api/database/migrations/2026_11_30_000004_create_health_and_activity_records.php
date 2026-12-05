<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('body_measurements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('measured_at');
            $table->string('type', 40);
            $table->decimal('value', 10, 3);
            $table->string('unit', 20);
            $table->string('source', 64)->default('gym_ralph');
            $table->string('idempotency_key', 100)->nullable();
            $table->text('conditions')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'type', 'measured_at']);
        });

        Schema::create('daily_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('steps')->nullable();
            $table->unsignedInteger('step_goal')->nullable();
            $table->decimal('distance', 10, 2)->nullable();
            $table->string('distance_unit', 12)->nullable();
            $table->unsignedInteger('active_minutes')->nullable();
            $table->unsignedInteger('walking_duration_seconds')->nullable();
            $table->decimal('estimated_calories', 10, 2)->nullable();
            $table->string('source', 64)->default('gym_ralph');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'date', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_activities');
        Schema::dropIfExists('body_measurements');
    }
};
