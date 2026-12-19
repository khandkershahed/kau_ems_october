<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BudgetVacantPost extends Model
{
    protected $table = 'budget_vacant_posts';

    protected $fillable = [
        'budget_fiscal_year_id',
        'category',
        'sub_category',
        'designation',
        'grade_number',
        'memo_no',
        'ad_date_source',
        'expected_joining_date',
        'pay_scale_label',
        'starting_basic',
        'post_count',
        'annual_basic_total',
        'special_benefit_total',
        'allowance_totals_json',
        'grand_total',
    ];

    protected $casts = [
        'budget_fiscal_year_id' => 'integer',
        'grade_number' => 'integer',
        'expected_joining_date' => 'date',
        'starting_basic' => 'float',
        'post_count' => 'integer',
        'annual_basic_total' => 'float',
        'special_benefit_total' => 'float',
        'allowance_totals_json' => 'array',
        'grand_total' => 'float',
    ];

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(BudgetFiscalYear::class, 'budget_fiscal_year_id');
    }
}
