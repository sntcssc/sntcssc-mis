<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            if (! Schema::hasIndex('enrollments', 'enrollments_user_batch_course_unique')) {
                $table->unique(['user_id', 'batch_id', 'course_id'], 'enrollments_user_batch_course_unique');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            if (Schema::hasIndex('enrollments', 'enrollments_user_batch_course_unique')) {
                $table->dropUnique('enrollments_user_batch_course_unique');
            }
        });
    }
};
