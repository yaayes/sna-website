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
        Schema::table('aidant_adhesion_forms', function (Blueprint $table) {
            $table->string('kind', 20)->default('adhesion');
            $table->unsignedSmallInteger('membership_year')->nullable()->index();
            $table->foreignId('coupon_id')->nullable()->index()->constrained()->nullOnDelete();
        });

        // Drafts keep the code as typed: their coupon is only resolved on submission. Forms submitted
        // before the coupon existed used a deleted coupon that had the same code.
        DB::statement(<<<'SQL'
            UPDATE aidant_adhesion_forms
            SET coupon_id = coupons.id
            FROM coupons
            WHERE coupons.code = aidant_adhesion_forms.coupon_code
              AND aidant_adhesion_forms.status <> 'draft'
              AND COALESCE(aidant_adhesion_forms.draft_completed_at, aidant_adhesion_forms.created_at) >= coupons.created_at
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('aidant_adhesion_forms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn(['kind', 'membership_year']);
        });
    }
};
