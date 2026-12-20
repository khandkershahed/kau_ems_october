<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BudgetEmployeeLine extends Model
{
    protected $table = 'budget_employee_lines';

    protected $fillable = [
        'budget_fiscal_year_id',
        'user_id',
        'present_post_joining_date',
        'appointment_type',
        'promotion_count',
        'upgradation_count',
        'basic_slice_1_months',
        'basic_slice_1_rate',
        'basic_slice_2_months',
        'basic_slice_2_rate',
        'basic_slice_3_months',
        'basic_slice_3_rate',
        'annual_basic_total',
        'basic_slices_json',
        'special_benefit_months',
        'special_benefit_rate',
        'special_benefit_total',
        'special_benefit_slices_json',
        'charge_allowance',
        'conveyance_allowance',
        'education_allowance',
        'hill_allowance',
        'house_rent_allowance',
        'medical_allowance',
        'mobile_allowance',
        'telephone_allowance',
        'tiffin_allowance',
        'washing_allowance',
        'intern_allowance',
        'festival_bonus',
        'recreation_allowance',
        'bangla_new_year_allowance',
        'others_allowance',
        'allowance_overrides_json',
        'total_allowances',
        'grand_total',
        'june_2026_basic',
        'nov_2026_current_basic',
        'warnings_json',
        'is_overridden',
        'override_note',
        'override_audit_json',
    ];

    protected $casts = [
        'budget_fiscal_year_id' => 'integer',
        'user_id' => 'integer',
        'present_post_joining_date' => 'date',
        'promotion_count' => 'integer',
        'upgradation_count' => 'integer',
        'basic_slice_1_months' => 'integer',
        'basic_slice_1_rate' => 'float',
        'basic_slice_2_months' => 'integer',
        'basic_slice_2_rate' => 'float',
        'basic_slice_3_months' => 'integer',
        'basic_slice_3_rate' => 'float',
        'annual_basic_total' => 'float',
        'basic_slices_json' => 'array',
        'special_benefit_months' => 'integer',
        'special_benefit_rate' => 'float',
        'special_benefit_total' => 'float',
        'special_benefit_slices_json' => 'array',
        'charge_allowance' => 'float',
        'conveyance_allowance' => 'float',
        'education_allowance' => 'float',
        'hill_allowance' => 'float',
        'house_rent_allowance' => 'float',
        'medical_allowance' => 'float',
        'mobile_allowance' => 'float',
        'telephone_allowance' => 'float',
        'tiffin_allowance' => 'float',
        'washing_allowance' => 'float',
        'intern_allowance' => 'float',
        'festival_bonus' => 'float',
        'recreation_allowance' => 'float',
        'bangla_new_year_allowance' => 'float',
        'others_allowance' => 'float',
        'allowance_overrides_json' => 'array',
        'total_allowances' => 'float',
        'grand_total' => 'float',
        'june_2026_basic' => 'float',
        'nov_2026_current_basic' => 'float',
        'warnings_json' => 'array',
        'is_overridden' => 'boolean',
        'override_audit_json' => 'array',
    ];

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(BudgetFiscalYear::class, 'budget_fiscal_year_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
