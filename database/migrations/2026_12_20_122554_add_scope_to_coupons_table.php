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
            $table->string('scope', 20)->default('adhesion')->index()->after('code');
        });

        // One default coupon per scope (adhesion, renewal) instead of one overall.
        DB::statement('DROP INDEX IF EXISTS coupons_single_default');
        DB::statement('CREATE UNIQUE INDEX coupons_single_default_per_scope ON coupons (scope) WHERE (is_default = true)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS coupons_single_default_per_scope');

        // Only the adhesion default can survive the single global default.
        DB::table('coupons')->where('scope', '!=', 'adhesion')->update(['is_default' => false]);
        DB::statement('CREATE UNIQUE INDEX coupons_single_default ON coupons (is_default) WHERE (is_default = true)');

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropIndex(['scope']);
            $table->dropColumn('scope');
        });
    }
};
