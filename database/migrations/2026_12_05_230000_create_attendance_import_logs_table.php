<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_import_logs', function (Blueprint $table) {
            $table->id();
            $table->string('batch_code', 60)->unique();
            $table->string('user_type', 20)->default('student')->index(); // student, staff, mixed
            $table->foreignId('course_id')->nullable()->constrained('courses')->nullOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->nullOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->nullOnDelete();
            $table->string('file_name', 255);
            $table->string('file_path', 500)->nullable();
            $table->string('status', 30)->default('confirmed')->index(); // analyzed, confirmed, failed, reverted
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('error_rows')->default(0);
            $table->unsignedInteger('inserted_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('present_count')->default(0);
            $table->unsignedInteger('absent_count')->default(0);
            $table->unsignedInteger('late_count')->default(0);
            $table->unsignedInteger('half_day_count')->default(0);
            $table->unsignedInteger('on_leave_count')->default(0);
            $table->unsignedInteger('holiday_count')->default(0);
            $table->unsignedInteger('calendar_holidays_synced')->default(0);
            $table->boolean('overwrite_existing')->default(true);
            $table->boolean('sync_calendar_holidays')->default(true);
            $table->json('analysis_summary')->nullable();
            $table->json('errors_summary')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('reverted_at')->nullable();
            $table->foreignId('reverted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_import_logs');
    }
};
