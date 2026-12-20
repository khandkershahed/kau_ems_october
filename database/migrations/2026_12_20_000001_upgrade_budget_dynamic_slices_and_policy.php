<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('budget_fiscal_years') && !Schema::hasColumn('budget_fiscal_years', 'policy_config_json')) {
            Schema::table('budget_fiscal_years', function (Blueprint $table) {
                $table->json('policy_config_json')->nullable()->after('notes');
            });
        }

        if (Schema::hasTable('budget_employee_lines')) {
            Schema::table('budget_employee_lines', function (Blueprint $table) {
                if (!Schema::hasColumn('budget_employee_lines', 'basic_slices_json')) {
                    $table->json('basic_slices_json')->nullable()->after('annual_basic_total');
                }
                if (!Schema::hasColumn('budget_employee_lines', 'special_benefit_slices_json')) {
                    $table->json('special_benefit_slices_json')->nullable()->after('special_benefit_total');
                }
                if (!Schema::hasColumn('budget_employee_lines', 'override_audit_json')) {
                    $table->json('override_audit_json')->nullable()->after('override_note');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('budget_employee_lines')) {
            Schema::table('budget_employee_lines', function (Blueprint $table) {
                foreach (['basic_slices_json', 'special_benefit_slices_json', 'override_audit_json'] as $col) {
                    if (Schema::hasColumn('budget_employee_lines', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('budget_fiscal_years') && Schema::hasColumn('budget_fiscal_years', 'policy_config_json')) {
            Schema::table('budget_fiscal_years', function (Blueprint $table) {
                $table->dropColumn('policy_config_json');
            });
        }
    }
};
