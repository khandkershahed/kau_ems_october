<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BudgetFiscalYear extends Model
{
    protected $table = 'budget_fiscal_years';

    protected $fillable = [
        'code',
        'start_date',
        'end_date',
        'status',
        'notes',
        'policy_config_json',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'policy_config_json' => 'array',
    ];

    public function employeeLines(): HasMany
    {
        return $this->hasMany(BudgetEmployeeLine::class, 'budget_fiscal_year_id');
    }

    public function vacantPosts(): HasMany
    {
        return $this->hasMany(BudgetVacantPost::class, 'budget_fiscal_year_id');
    }
}
