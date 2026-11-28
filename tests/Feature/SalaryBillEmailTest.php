<?php

namespace Tests\Feature;

use App\Exceptions\HistoricalSalaryImmutableException;
use App\Mail\SalaryBillReviewMail;
use App\Models\SalaryGenerate;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

final class SalaryBillEmailTest extends TestCase
{
    private const NOVEMBER = ['year' => 2026, 'month' => 11];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Mail::fake();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->boolean('isActive')->default(true);
        });
        $migration = require database_path('migrations/2026_11_28_000001_make_users_email_nullable.php');
        $migration->up();
        $migration = require database_path('migrations/2026_11_28_000002_create_salary_bill_email_logs_table.php');
        $migration->up();
        Schema::create('employee_infos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('employeeCode');
            $table->string('jobStatus')->default('permanent');
            $table->json('additionObjects')->nullable();
        });
        Schema::create('payroll_component_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('salary_monthly_component_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->integer('year');
            $table->integer('month');
            $table->foreignId('payroll_component_type_id');
            $table->decimal('arrear_amount', 12, 2);
        });
        Schema::create('salary_generates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->integer('monthId');
            $table->integer('salaryGenerationYear');
            $table->string('name');
            $table->string('designation');
            $table->string('reviewStatus')->default('pending');
            $table->json('salaryAllowanceCalcObject');
            $table->json('salaryDeductionCalcObject');
            $table->decimal('totalAllowance', 12, 2);
            $table->decimal('totalDeduction', 12, 2);
            $table->decimal('salaryTotal', 12, 2);
            $table->timestamps();
        });

        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Payroll Operator', 'email' => 'operator@example.test'],
            ['id' => 2, 'name' => 'Test Employee', 'email' => 'employee@example.test'],
            ['id' => 3, 'name' => 'Test Employee Missing Email', 'email' => null],
            ['id' => 4, 'name' => 'Test Employee Invalid Email', 'email' => 'invalid'],
            ['id' => 5, 'name' => 'Test Employee Placeholder AC', 'email' => 'emp30133@kau.ac.bd'],
            ['id' => 6, 'name' => 'Test Employee Placeholder EDU', 'email' => 'emp_20082@kau.edu.bd'],
            ['id' => 7, 'name' => 'Test Non-Employee', 'email' => 'emp-500_2@kau.ac.bd'],
        ]);
        foreach ([2, 3, 4, 5, 6] as $id) {
            DB::table('employee_infos')->insert([
                'user_id' => $id,
                'employeeCode' => "TEST-{$id}",
                'additionObjects' => json_encode([['name' => 'Basic Pay', 'calcType' => 'fixed', 'amount' => 2000]]),
            ]);
        }
        DB::table('payroll_component_types')->insert([
            ['id' => 1, 'name' => 'Basic Pay'],
            ['id' => 2, 'name' => 'Revenue Stamp'],
        ]);
        foreach ([1 => 75, 2 => 5] as $typeId => $amount) {
            DB::table('salary_monthly_component_adjustments')->insert(self::NOVEMBER + [
                'user_id' => 2, 'payroll_component_type_id' => $typeId, 'arrear_amount' => $amount,
            ]);
        }
        $this->actingAs(User::findOrFail(1));
    }

    public function test_sends_the_live_draft_with_itemized_november_arrears(): void
    {
        $this->postJson(route('salary-estimation.bill-emails.send', 2), self::NOVEMBER)
            ->assertOk()->assertJsonPath('sent_count', 1);

        Mail::assertSent(SalaryBillReviewMail::class, function (SalaryBillReviewMail $mail) {
            $this->assertTrue($mail->hasTo('employee@example.test'));
            $this->assertSame('Salary bill for the month of November, 2026', $mail->envelope()->subject);
            $mail->assertSeeInHtml('Khulna Agricultural University')
                ->assertSeeInHtml('Salary Bill')
                ->assertSeeInHtml('Draft Bill for Verification')
                ->assertSeeInHtml('Service ID')
                ->assertSeeInHtml('TEST-2')
                ->assertSeeInHtml('2026-11')
                ->assertSeeInHtml('Allowances')
                ->assertSeeInHtml('Basic Pay')
                ->assertSeeInHtml('75.00')
                ->assertSeeInHtml('Gross Salary')
                ->assertSeeInHtml('2,075.00')
                ->assertSeeInHtml('Deductions')
                ->assertSeeInHtml('Revenue Stamp')
                ->assertSeeInHtml('5.00')
                ->assertSeeInHtml('Total Deductions')
                ->assertSeeInHtml('15.00')
                ->assertSeeInHtml('Net Payable')
                ->assertSeeInHtml('2,060.00')
                ->assertSeeInHtml('In word:')
                ->assertSeeInHtml('Taka Two Thousand Sixty only.')
                ->assertSeeInHtml('Bank A/C:')
                ->assertSeeInHtml('STAMP')
                ->assertSeeInHtml('Signature of Employee')
                ->assertSeeInHtml('border:1px solid #222')
                ->assertSeeInHtml('Finance & Accounts Office');

            return true;
        });
        $this->assertDatabaseCount('salary_generates', 0);
    }

    public function test_sends_custom_subject_and_body_with_placeholder_interpolation(): void
    {
        $payload = self::NOVEMBER + [
            'subject' => 'Custom Salary Notice - {month_year} ({employee_name})',
            'custom_body' => "Hello {employee_name},\nPlease verify your {month_year} salary bill within 3 days.",
        ];

        $this->postJson(route('salary-estimation.bill-emails.send', 2), $payload)
            ->assertOk()->assertJsonPath('sent_count', 1);

        Mail::assertSent(SalaryBillReviewMail::class, function (SalaryBillReviewMail $mail) {
            $this->assertSame('Custom Salary Notice - November, 2026 (Test Employee)', $mail->envelope()->subject);
            $mail->assertSeeInHtml('Hello Test Employee,')
                ->assertSeeInHtml('Please verify your November, 2026 salary bill within 3 days.')
                ->assertSeeInHtml('Gross Salary')
                ->assertSeeInHtml('Total Deductions')
                ->assertSeeInHtml('Net Payable')
                ->assertSeeInHtml('In word:');

            return true;
        });
    }

    public function test_sends_the_frozen_posted_bill_for_a_later_month(): void
    {
        $posted = $this->postedBill(12);

        $this->postJson(route('salary-estimation.bill-emails.send', 2), ['year' => 2026, 'month' => 12])
            ->assertOk();

        Mail::assertSent(SalaryBillReviewMail::class, function (SalaryBillReviewMail $mail) {
            $this->assertSame('Salary bill for the month of December, 2026', $mail->envelope()->subject);
            $mail->assertSeeInHtml('2026-12')
                ->assertSeeInHtml('1,234.00')
                ->assertSeeInHtml('Gross Salary')
                ->assertSeeInHtml('Total Deductions')
                ->assertSeeInHtml('Net Payable')
                ->assertSeeInHtml('1,224.00')
                ->assertSeeInHtml('Taka One Thousand Two Hundred Twenty Four only.')
                ->assertDontSeeInHtml('Draft Bill for Verification');

            return true;
        });
        $this->assertSame($posted->getAttributes(), $posted->fresh()->getAttributes());
    }

    public function test_bulk_queues_valid_employees_and_reports_missing_or_invalid_addresses(): void
    {
        $this->postJson(route('salary-estimation.bill-emails.bulk'), self::NOVEMBER + ['search' => 'Test Employee'])
            ->assertOk()->assertJsonPath('queued_count', 1)
            ->assertJsonPath('skipped.0.user_id', 3)->assertJsonPath('skipped.1.user_id', 4)
            ->assertJsonPath('skipped.2.user_id', 5)->assertJsonPath('skipped.3.user_id', 6)
            ->assertJsonCount(4, 'skipped')
            ->assertJsonCount(0, 'failed');

        Mail::assertQueuedCount(1);
        Mail::assertQueued(SalaryBillReviewMail::class, fn (SalaryBillReviewMail $mail) =>
            $mail->hasTo('employee@example.test')
            && $mail->connection === 'database'
            && $mail->queue === 'salary-bill-emails');
        Mail::assertNothingSent();
    }

    public function test_single_send_rejects_invalid_email(): void
    {
        foreach ([4, 5, 6] as $id) {
            $this->postJson(route('salary-estimation.bill-emails.send', $id), self::NOVEMBER)
                ->assertUnprocessable()->assertJsonValidationErrors('email');
        }

        Mail::assertNothingOutgoing();
    }

    public function test_cleanup_lists_active_and_inactive_placeholders_and_clears_them_only_with_apply(): void
    {
        DB::table('users')->where('id', 6)->update(['isActive' => false]);
        DB::table('users')->where('id', 4)->update(['email' => 'EMP-42_7@KAU.EDU.BD']);

        $this->artisan('kau:clean-placeholder-emails')
            ->expectsTable(['User ID', 'Employee', 'Placeholder email', 'Status'], [
                [4, 'Test Employee Invalid Email', 'EMP-42_7@KAU.EDU.BD', 'Active'],
                [5, 'Test Employee Placeholder AC', 'emp30133@kau.ac.bd', 'Active'],
                [6, 'Test Employee Placeholder EDU', 'emp_20082@kau.edu.bd', 'Inactive'],
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => 5, 'email' => 'emp30133@kau.ac.bd']);
        $this->assertDatabaseHas('users', ['id' => 6, 'email' => 'emp_20082@kau.edu.bd']);

        $this->artisan('kau:clean-placeholder-emails', ['--apply' => true])
            ->expectsOutput('Cleared 3 placeholder employee email(s).')
            ->assertSuccessful();

        foreach ([4, 5, 6] as $id) {
            $this->assertDatabaseHas('users', ['id' => $id, 'email' => null]);
        }
        $this->assertDatabaseHas('users', ['id' => 2, 'email' => 'employee@example.test']);
        $this->assertDatabaseHas('users', ['id' => 7, 'email' => 'emp-500_2@kau.ac.bd']);

        $this->artisan('kau:clean-placeholder-emails', ['--apply' => true])
            ->expectsOutput('Cleared 0 placeholder employee email(s).')
            ->assertSuccessful();
    }

    public function test_the_queue_releases_salary_bill_emails_for_two_minutes_when_the_hourly_limit_is_hit(): void
    {
        $limiter = RateLimiter::limiter('salary-bill-emails');
        $this->assertSame(170, $limiter(null)->maxAttempts);
        $this->assertSame(3600, $limiter(null)->decaySeconds);
        config(['mail.salary_bill_hourly_limit' => 1]);
        Queue::fake();

        $mail = (new SalaryBillReviewMail(null))->onQueue('salary-bill-emails');
        $mail->queue(Queue::getFacadeRoot());
        $payload = serialize(Queue::pushed(SendQueuedMailable::class)->sole());
        $handled = 0;
        $send = function (SendQueuedMailable $job) use (&$handled) {
            app(Pipeline::class)->send($job)->through($job->middleware)->then(function () use (&$handled) {
                $handled++;
            });
        };

        $first = unserialize($payload)->withFakeQueueInteractions();
        $send($first);
        $this->assertSame(1, $handled);
        $first->assertNotReleased();

        $second = unserialize($payload)->withFakeQueueInteractions();
        $send($second);
        $this->assertSame(1, $handled);
        $second->assertReleased(120);
        $this->assertGreaterThan(now()->addHour(), $second->retryUntil());

        $this->travel(1)->hours();
        $third = unserialize($payload)->withFakeQueueInteractions();
        $send($third);
        $this->assertSame(2, $handled);
        $third->assertNotReleased();
    }

    public function test_bulk_queues_a_posted_bill_and_a_draft_with_spaced_delivery(): void
    {
        $this->postedBill(11);
        DB::table('users')->where('id', 3)->update(['email' => 'draft@example.test']);

        $this->postJson(route('salary-estimation.bill-emails.bulk'), self::NOVEMBER + [
            'userIds' => [2, 2, 3],
            'subject' => 'Bulk Bill for {month_year}',
            'custom_body' => 'Dear {employee_name}, review your {month_year} salary bill.',
        ])
            ->assertOk()->assertJsonPath('queued_count', 2)->assertJsonCount(0, 'skipped');

        [$posted, $draft] = Mail::queued(SalaryBillReviewMail::class)->all();
        $this->assertTrue($posted->hasTo('employee@example.test'));
        $this->assertTrue($draft->hasTo('draft@example.test'));
        $this->assertSame(20, $draft->delay->getTimestamp() - $posted->delay->getTimestamp());
        $this->assertSame('Bulk Bill for November, 2026', $posted->envelope()->subject);
        $this->assertSame('Bulk Bill for November, 2026', $draft->envelope()->subject);
        $posted->assertSeeInHtml('Dear Test Employee, review your November, 2026 salary bill.')
            ->assertDontSeeInHtml('Draft Bill for Verification');
        $draft->assertSeeInHtml('Dear Test Employee Missing Email, review your November, 2026 salary bill.')
            ->assertSeeInHtml('Draft Bill for Verification');
    }

    public function test_historical_bills_remain_untouched_and_immutable(): void
    {
        $posted = $this->postedBill(10);
        $historical = ['year' => 2026, 'month' => 10];

        $this->postJson(route('salary-estimation.bill-emails.send', 2), $historical)
            ->assertUnprocessable()->assertJsonFragment(['status' => 422]);
        $this->postJson(route('salary-estimation.bill-emails.bulk'), $historical + ['userIds' => [2]])
            ->assertUnprocessable()->assertJsonFragment(['status' => 422]);

        Mail::assertNothingOutgoing();
        $this->assertSame($posted->getAttributes(), $posted->fresh()->getAttributes());
        $this->expectException(HistoricalSalaryImmutableException::class);
        $posted->update(['salaryTotal' => 1]);
    }

    public function test_real_sync_send_and_queued_job_record_delivery_and_terminal_failure(): void
    {
        config([
            'mail.default' => 'array',
            'mail.from' => ['address' => 'payroll@example.test', 'name' => 'Payroll'],
        ]);
        $manager = new MailManager($this->app);
        Mail::swap($manager);
        Queue::fake();

        $this->postJson(route('salary-estimation.bill-emails.send', 2), self::NOVEMBER)->assertOk();
        $this->assertDatabaseHas('salary_bill_email_logs', [
            'id' => 1, 'user_id' => 2, 'employee_code' => 'TEST-2',
            'recipient_email' => 'employee@example.test', 'status' => 'sent', 'queued_at' => null,
        ]);
        $this->assertNotNull(DB::table('salary_bill_email_logs')->where('id', 1)->value('sent_at'));

        $this->postJson(route('salary-estimation.bill-emails.bulk'), self::NOVEMBER + ['userIds' => [2]])
            ->assertOk()->assertJsonPath('queued_count', 1);
        $successful = unserialize(serialize(Queue::pushed(SendQueuedMailable::class)->sole()));
        $this->assertDatabaseHas('salary_bill_email_logs', ['id' => 2, 'status' => 'queued', 'sent_at' => null]);
        $this->assertNotNull(DB::table('salary_bill_email_logs')->where('id', 2)->value('queued_at'));
        $successful->handle($manager);
        $this->assertDatabaseHas('salary_bill_email_logs', ['id' => 2, 'status' => 'sent', 'error_message' => null]);
        $this->assertNotNull(DB::table('salary_bill_email_logs')->where('id', 2)->value('sent_at'));

        $this->postJson(route('salary-estimation.bill-emails.bulk'), self::NOVEMBER + [
            'userIds' => [2], 'subject' => 'Retry {month_year}', 'custom_body' => 'Original message for {employee_name}.',
        ])->assertOk();
        $failed = unserialize(serialize(Queue::pushed(SendQueuedMailable::class)->last()));
        $failure = new RuntimeException('Transport refused the message.');
        Event::listen(MessageSending::class, static fn () => throw $failure);
        try {
            $failed->handle($manager);
            $this->fail('Expected the transport failure to propagate to the queue worker.');
        } catch (RuntimeException $e) {
            $this->assertSame($failure, $e);
        }
        $this->assertDatabaseHas('salary_bill_email_logs', ['id' => 3, 'status' => 'queued']);
        $failed->failed($failure);
        $this->assertDatabaseHas('salary_bill_email_logs', [
            'id' => 3, 'status' => 'failed', 'error_message' => $failure->getMessage(),
        ]);
        $this->assertNotNull(DB::table('salary_bill_email_logs')->where('id', 3)->value('failed_at'));

        $this->postJson(route('salary-estimation.bill-emails.send', 2), self::NOVEMBER)->assertStatus(502);
        $this->assertDatabaseHas('salary_bill_email_logs', ['id' => 4, 'status' => 'failed', 'queued_at' => null]);
        Event::forget(MessageSending::class);

        $retryRoute = route('reports.email-delivery-logs.resend');
        $this->postJson($retryRoute, ['ids' => [1, 3]])->assertOk()->assertJsonPath('queued_count', 1);
        $this->postJson($retryRoute, ['ids' => [3]])->assertOk()->assertJsonPath('queued_count', 0);
        Queue::assertPushed(SendQueuedMailable::class, 3);
        $this->assertDatabaseHas('salary_bill_email_logs', [
            'id' => 3, 'status' => 'queued', 'failed_at' => null, 'error_message' => null,
        ]);
        $retry = Queue::pushed(SendQueuedMailable::class)->last();
        $this->assertSame('salary-bill-emails', $retry->queue);
        $this->assertSame('Retry November, 2026', $retry->mailable->envelope()->subject);
        $retry->mailable->assertSeeInHtml('Original message for Test Employee.');
        $retry->handle($manager);
        $this->assertDatabaseHas('salary_bill_email_logs', ['id' => 3, 'status' => 'sent', 'retry_templates' => null]);

        $this->postJson($retryRoute, ['month' => 12])->assertOk()->assertJsonPath('queued_count', 0);
        $this->postJson($retryRoute, self::NOVEMBER)->assertOk()->assertJsonPath('queued_count', 1);
        $this->assertDatabaseHas('salary_bill_email_logs', ['id' => 4, 'status' => 'queued']);
        $this->assertDatabaseCount('salary_bill_email_logs', 4);
    }

    public function test_report_filters_by_status_month_and_employee_search_and_deletes_only_requested_logs(): void
    {
        $this->withoutVite();
        $base = [
            'user_id' => 2, 'employee_code' => 'TEST-2', 'employee_name' => 'Test Employee',
            'recipient_email' => 'employee@example.test', 'salary_year' => 2026,
        ];
        foreach ([
            [1, 11, 'failed', 'One', now()->subDays(45)],
            [2, 12, 'failed', 'Two', now()->subDays(45)],
            [3, 11, 'sent', 'Three', now()->subDays(45)],
            [4, 11, 'failed', 'Four', now()],
            [5, 11, 'queued', 'Five', now()],
        ] as [$id, $month, $status, $name, $createdAt]) {
            DB::table('salary_bill_email_logs')->insert([
                'id' => $id, 'month_id' => $month, 'status' => $status,
                'employee_name' => 'Test Employee '.$name, 'created_at' => $createdAt,
            ] + $base);
        }

        $report = 'reports.email-delivery-logs.index';
        $this->get(route($report))->assertInertia(fn (Assert $page) => $page
            ->component('Reports/EmailDeliveryLogs')->where('logs.per_page', 50)
            ->where('summary', ['total' => 5, 'sent' => 1, 'pending' => 1, 'failed' => 3]));
        foreach (['one', 'test-2', 'employee@example.test'] as $search) {
            $this->get(route($report, self::NOVEMBER + ['status' => 'failed', 'search' => $search]))
                ->assertInertia(fn (Assert $page) => $page
                    ->where('logs.data.0.id', $search === 'one' ? 1 : 4)
                    ->has('logs.data', $search === 'one' ? 1 : 2)
                    ->missing('logs.data.0.retry_templates'));
        }

        $delete = route('reports.email-delivery-logs.bulk-delete');
        $this->deleteJson($delete)->assertUnprocessable()->assertJsonValidationErrors('filters');
        $this->deleteJson($delete, ['ids' => [3, 5]])->assertOk()->assertJsonPath('deleted_count', 2);
        $this->deleteJson($delete, self::NOVEMBER + ['status' => 'failed', 'older_than_days' => 30])
            ->assertOk()->assertJsonPath('deleted_count', 1);
        $this->assertSame([2, 4], DB::table('salary_bill_email_logs')->orderBy('id')->pluck('id')->all());
    }

    private function postedBill(int $month): SalaryGenerate
    {
        return SalaryGenerate::create([
            'user_id' => 2,
            'name' => 'Test Employee',
            'designation' => 'Test Designation',
            'monthId' => $month,
            'salaryGenerationYear' => 2026,
            'salaryAllowanceCalcObject' => [['name' => 'Basic Pay', 'amount' => 1234]],
            'salaryDeductionCalcObject' => [['name' => 'Revenue Stamp', 'amount' => 10]],
            'totalAllowance' => 1234,
            'totalDeduction' => 10,
            'salaryTotal' => 1224,
        ])->refresh();
    }
}
