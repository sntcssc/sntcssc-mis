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
        Schema::table('batch_courses', function (Blueprint $table) {
            if (! Schema::hasColumn('batch_courses', 'inauguration_date')) {
                $table->date('inauguration_date')->nullable()->after('fee');
            }
            if (! Schema::hasColumn('batch_courses', 'inauguration_type')) {
                $table->string('inauguration_type', 30)->nullable()->default('inauguration')->after('inauguration_date');
            }
            if (! Schema::hasColumn('batch_courses', 'mode')) {
                $table->string('mode', 30)->nullable()->default('offline')->after('inauguration_type');
            }
            if (! Schema::hasColumn('batch_courses', 'is_end_date_expected')) {
                $table->boolean('is_end_date_expected')->default(false)->after('end_date');
            }
            if (! Schema::hasColumn('batch_courses', 'schedule_label')) {
                $table->string('schedule_label', 150)->nullable()->after('is_end_date_expected');
            }
            if (! Schema::hasColumn('batch_courses', 'milestones')) {
                $table->json('milestones')->nullable()->after('schedule_label');
            }
            if (! Schema::hasColumn('batch_courses', 'created_by')) {
                $table->foreignId('created_by')->nullable()->after('remarks')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('batch_courses', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('batch_courses', 'deleted_by')) {
                $table->foreignId('deleted_by')->nullable()->after('updated_by')->constrained('users')->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('batch_courses', function (Blueprint $table) {
            $columns = [
                'inauguration_date',
                'inauguration_type',
                'mode',
                'is_end_date_expected',
                'schedule_label',
                'milestones',
            ];

            foreach (['created_by', 'updated_by', 'deleted_by'] as $fk) {
                if (Schema::hasColumn('batch_courses', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }

            foreach ($columns as $col) {
                if (Schema::hasColumn('batch_courses', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
