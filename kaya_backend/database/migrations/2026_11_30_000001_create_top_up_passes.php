<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
    Top-up features last a set time, and each package opens its own set.

    Any top-up used to open every Top-up feature for good, so the smallest
    package bought everything once. A package now has a level (which features)
    and pass days (for how long), and may be on sale (discount_percent). Each
    purchase is a pass; an account has the features of its best pass running.

    Accounts that topped up before this keep the middle level for 30 days, so
    nobody loses what they paid for overnight.
*/
return new class extends Migration
{
    /** name => [level, pass_days] for the packages KAYA has sold. */
    private const KNOWN = [
        'Load' => [1, 7],
        'Regular' => [2, 30],
        'Sulit' => [3, 30],
        'Negosyo' => [4, 60],
        'Business Starter' => [3, 30],
        'Business Growth' => [4, 60],
        'Business Scale' => [4, 90],
    ];

    public function up(): void
    {
        Schema::table('credit_packages', function (Blueprint $table) {
            $table->unsignedTinyInteger('level')->default(1)->after('credits');
            $table->unsignedSmallInteger('pass_days')->default(30)->after('level');
            $table->unsignedTinyInteger('discount_percent')->default(0)->after('amount_centavos');
            $table->string('badge', 20)->nullable()->after('discount_percent');
        });

        foreach (self::KNOWN as $name => [$level, $days]) {
            DB::table('credit_packages')->where('name', $name)->update(['level' => $level, 'pass_days' => $days]);
        }

        Schema::create('top_up_passes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('credit_payment_id')->nullable()->constrained('credit_payments')->nullOnDelete();
            $table->unsignedTinyInteger('level');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->timestamps();
            $table->index(['user_id', 'ends_at']);
        });

        // Topped up before passes existed, and not taken back.
        $reversed = DB::table('credit_transactions')->where('reason', 'topup_reversed')->whereNotNull('refunds_transaction_id')->pluck('refunds_transaction_id');
        $userIds = DB::table('credit_transactions')->where('reason', 'topup')->whereNotIn('id', $reversed)->distinct()->pluck('user_id');
        $now = now();
        foreach ($userIds->chunk(500) as $chunk) {
            DB::table('top_up_passes')->insert($chunk->map(fn ($id) => [
                'user_id' => $id, 'level' => 2, 'starts_at' => $now, 'ends_at' => $now->copy()->addDays(30),
                'created_at' => $now, 'updated_at' => $now,
            ])->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('top_up_passes');
        Schema::table('credit_packages', fn (Blueprint $t) => $t->dropColumn(['level', 'pass_days', 'discount_percent', 'badge']));
    }
};
