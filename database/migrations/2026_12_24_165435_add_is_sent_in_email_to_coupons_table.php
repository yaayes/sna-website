<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->boolean('is_sent_in_email')->default(false)->after('is_default');
        });

        // Until now, the default renewal coupon was also the one meant for the emails.
        DB::table('coupons')->where('scope', 'renewal')->where('is_default', true)->update(['is_sent_in_email' => true]);

        // The emails contain a single coupon per scope.
        DB::statement('CREATE UNIQUE INDEX coupons_single_sent_in_email_per_scope ON coupons (scope) WHERE (is_sent_in_email = true)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS coupons_single_sent_in_email_per_scope');

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn('is_sent_in_email');
        });
    }
};
