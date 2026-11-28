<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CleanPlaceholderEmployeeEmails extends Command
{
    protected $signature = 'kau:clean-placeholder-emails {--apply : Clear matching employee emails}';

    protected $description = 'List or clear placeholder emails for active and inactive employees';

    public function handle(): int
    {
        $apply = $this->option('apply');
        $matches = [];
        $cleared = 0;

        $employees = User::query()->whereHas('employeeInfo')->whereNotNull('email')
            ->select('id', 'name', 'email', 'isActive')->lazyById();

        foreach ($employees as $employee) {
            if (! User::isPlaceholderEmail($employee->email)) {
                continue;
            }

            $matches[] = [$employee->id, $employee->name, $employee->email, $employee->isActive ? 'Active' : 'Inactive'];

            if ($apply) {
                $cleared += DB::table('users')->where('id', $employee->id)->where('email', $employee->email)
                    ->update(['email' => null]);
            }
        }

        $this->table(['User ID', 'Employee', 'Placeholder email', 'Status'], $matches);

        if ($apply) {
            $this->info("Cleared {$cleared} placeholder employee email(s).");
        } else {
            $this->info('Dry run. Found '.count($matches).' placeholder employee email(s). Run with --apply to clear them.');
        }

        return self::SUCCESS;
    }
}
