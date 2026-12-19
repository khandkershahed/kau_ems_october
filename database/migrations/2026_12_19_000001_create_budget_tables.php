<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('budget_fiscal_years')) {
            Schema::create('budget_fiscal_years', function (Blueprint $table) {
                $table->id();
                $table->string('code', 32)->unique();
                $table->date('start_date');
                $table->date('end_date');
                $table->enum('status', ['draft', 'locked'])->default('draft');
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('budget_employee_lines')) {
            Schema::create('budget_employee_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('budget_fiscal_year_id')
                    ->constrained('budget_fiscal_years')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('user_id')->index();

                // Profile snapshot / override fields for Excel Cols I-L
                $table->date('present_post_joining_date')->nullable();
                $table->string('appointment_type', 100)->nullable();
                $table->unsignedTinyInteger('promotion_count')->default(0);
                $table->unsignedTinyInteger('upgradation_count')->default(0);

                // 3-slice Basic Pay (default total months = 12, FY-scoped overrideable)
                $table->unsignedTinyInteger('basic_slice_1_months')->default(0);
                $table->decimal('basic_slice_1_rate', 12, 2)->default(0.00);
                $table->unsignedTinyInteger('basic_slice_2_months')->default(0);
                $table->decimal('basic_slice_2_rate', 12, 2)->default(0.00);
                $table->unsignedTinyInteger('basic_slice_3_months')->default(0);
                $table->decimal('basic_slice_3_rate', 12, 2)->default(0.00);
                $table->decimal('annual_basic_total', 14, 2)->default(0.00);

                // Special Benefit (Col P)
                $table->unsignedTinyInteger('special_benefit_months')->default(0);
                $table->decimal('special_benefit_rate', 12, 2)->default(0.00);
                $table->decimal('special_benefit_total', 14, 2)->default(0.00);

                // 15 Annualized allowances
                $table->decimal('charge_allowance', 14, 2)->default(0.00);
                $table->decimal('conveyance_allowance', 14, 2)->default(0.00);
                $table->decimal('education_allowance', 14, 2)->default(0.00);
                $table->decimal('hill_allowance', 14, 2)->default(0.00);
                $table->decimal('house_rent_allowance', 14, 2)->default(0.00);
                $table->decimal('medical_allowance', 14, 2)->default(0.00);
                $table->decimal('mobile_allowance', 14, 2)->default(0.00);
                $table->decimal('telephone_allowance', 14, 2)->default(0.00);
                $table->decimal('tiffin_allowance', 14, 2)->default(0.00);
                $table->decimal('washing_allowance', 14, 2)->default(0.00);
                $table->decimal('intern_allowance', 14, 2)->default(0.00);
                $table->decimal('festival_bonus', 14, 2)->default(0.00);
                $table->decimal('recreation_allowance', 14, 2)->default(0.00);
                $table->decimal('bangla_new_year_allowance', 14, 2)->default(0.00);
                $table->decimal('others_allowance', 14, 2)->default(0.00);

                // Per-allowance FY-scoped overrides: {key: {months, monthly_rate, override_total}}
                $table->json('allowance_overrides_json')->nullable();

                // Totals: Col AF & Col AG
                $table->decimal('total_allowances', 14, 2)->default(0.00);
                $table->decimal('grand_total', 14, 2)->default(0.00);

                // Audit baselines & override state
                $table->decimal('june_2026_basic', 12, 2)->default(0.00);
                $table->decimal('nov_2026_current_basic', 12, 2)->default(0.00);
                $table->json('warnings_json')->nullable();
                $table->boolean('is_overridden')->default(false);
                $table->text('override_note')->nullable();
                $table->timestamps();

                $table->unique(['budget_fiscal_year_id', 'user_id'], 'budget_emp_lines_fy_user_unique');
            });
        }

        if (!Schema::hasTable('budget_vacant_posts')) {
            Schema::create('budget_vacant_posts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('budget_fiscal_year_id')
                    ->constrained('budget_fiscal_years')
                    ->cascadeOnDelete();
                $table->enum('category', ['Teacher', 'Officer', 'Class 3', 'Class 4']);
                $table->string('sub_category', 120);
                $table->string('designation', 160);
                $table->unsignedTinyInteger('grade_number');
                $table->string('memo_no', 160)->nullable();
                $table->string('ad_date_source', 255)->nullable();
                $table->date('expected_joining_date')->nullable();
                $table->string('pay_scale_label', 120)->nullable();
                $table->decimal('starting_basic', 12, 2)->default(0.00);
                $table->unsignedSmallInteger('post_count')->default(1);
                $table->decimal('annual_basic_total', 14, 2)->default(0.00);
                $table->decimal('special_benefit_total', 14, 2)->default(0.00);
                $table->json('allowance_totals_json')->nullable();
                $table->decimal('grand_total', 14, 2)->default(0.00);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_vacant_posts');
        Schema::dropIfExists('budget_employee_lines');
        Schema::dropIfExists('budget_fiscal_years');
    }
};
