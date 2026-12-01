<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('field_notes', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('title');
            $table->string('category', 100);
            $table->longText('observed_behaviour');
            $table->longText('expected_behaviour');
            $table->longText('impact');
            $table->longText('evidence_and_record_ids');
            $table->longText('proposed_v2_improvement');
            $table->longText('acceptance_criteria');
            $table->string('status', 40);
            $table->string('idempotency_key', 100);
            $table->string('source', 64)->default('gym_ralph');
            $table->string('sync_status', 40)->default('pending');
            $table->string('github_commit_sha', 64)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->text('sync_error')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'date']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_notes');
    }
};
