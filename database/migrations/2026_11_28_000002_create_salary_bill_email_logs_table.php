<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_bill_email_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('employee_code')->nullable();
            $table->string('employee_name');
            $table->string('recipient_email');
            $table->unsignedSmallInteger('salary_year');
            $table->unsignedTinyInteger('month_id');
            $table->enum('status', ['queued', 'sent', 'failed'])->index();
            $table->string('subject')->nullable();
            $table->text('error_message')->nullable();
            $table->text('retry_templates')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index(['salary_year', 'month_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_bill_email_logs');
    }
};
