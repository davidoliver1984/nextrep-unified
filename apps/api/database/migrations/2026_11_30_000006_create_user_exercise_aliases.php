<?php

use App\Services\GymRalphIntegration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_exercise_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exercise_id')->constrained()->cascadeOnDelete();
            $table->string('alias');
            $table->string('normalized_alias');
            $table->string('source', 64)->default('confirmed_by_athlete');
            $table->timestamp('confirmed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'normalized_alias']);
            $table->index(['user_id', 'exercise_id']);
        });

        $mappings = [
            1054 => ['bench press', 'flat bench'],
            1109 => ['incline db press'],
            2946 => ['close grip db press', 'close-grip db press'],
            2964 => ['standing cable fly', 'standing cable flys'],
            2950 => ['low to high fly', 'low-to-high flys'],
            3015 => ['v bar pushdown', 'v-bar pushdowns'],
            2953 => ['pullover', 'pullovers'],
            2968 => ['uprights', 'upright dips'],
            1476 => ['straight arm pulldown'],
            3004 => ['very wide pulldown'],
            3003 => ['standard pulldown'],
            2922 => ['single arm rows'],
            2716 => ['smith ohp'],
            851 => ['machine preacher'],
            3014 => ['shrugs'],
            3007 => ['leg press'],
            1353 => ['leg curl'],
            2102 => ['leg extension'],
            2959 => ['hip abductor'],
            3008 => ['hip thrust'],
            3012 => ['overhead rope'],
            3005 => ['farmers', "farmer's carry", 'farmers carry', "farmer's walk", "dumbbell farmer's walk"],
        ];

        $userIds = DB::table('personal_access_tokens')
            ->where('name', 'chatgpt-sites')
            ->where('tokenable_type', 'App\\Models\\User')
            ->distinct()
            ->pluck('tokenable_id');
        $normalizer = app(GymRalphIntegration::class);
        $now = now();

        foreach ($userIds as $userId) {
            foreach ($mappings as $exerciseId => $aliases) {
                if (! DB::table('exercises')->where('id', $exerciseId)->exists()) {
                    continue;
                }

                foreach ($aliases as $alias) {
                    DB::table('user_exercise_aliases')->insertOrIgnore([
                        'user_id' => $userId,
                        'exercise_id' => $exerciseId,
                        'alias' => $alias,
                        'normalized_alias' => $normalizer->normalize($alias),
                        'source' => 'confirmed_by_athlete',
                        'confirmed_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_exercise_aliases');
    }
};
