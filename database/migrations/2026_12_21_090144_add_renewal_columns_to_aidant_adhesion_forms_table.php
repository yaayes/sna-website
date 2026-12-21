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

        Schema::table('payments', function (Blueprint $table) {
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

        DB::statement(<<<'SQL'
            UPDATE payments
            SET coupon_id = aidant_adhesion_forms.coupon_id
            FROM form_submissions, aidant_adhesion_forms
            WHERE form_submissions.id = payments.form_submission_id
              AND form_submissions.formable_type = 'App\Models\AidantAdhesionForm'
              AND aidant_adhesion_forms.id = form_submissions.formable_id
              AND aidant_adhesion_forms.coupon_id IS NOT NULL
        SQL);

        // Uses were counted on submission, paid or not: keep only the completed adhesions.
        DB::statement(<<<'SQL'
            UPDATE coupons
            SET uses_count = (
                SELECT count(*)
                FROM aidant_adhesion_forms
                WHERE aidant_adhesion_forms.coupon_id = coupons.id
                  AND aidant_adhesion_forms.status = 'completed'
            )
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
        });

        Schema::table('aidant_adhesion_forms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn(['kind', 'membership_year']);
        });
    }
};
