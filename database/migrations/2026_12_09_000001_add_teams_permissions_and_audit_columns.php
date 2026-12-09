<?php

use App\Models\Setting;
use App\Services\RbacService;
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
        if (Schema::hasTable('teams')) {
            Schema::table('teams', function (Blueprint $table) {
                if (! Schema::hasColumn('teams', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('is_personal')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('teams', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('teams', 'deleted_by')) {
                    $table->foreignId('deleted_by')->nullable()->after('updated_by')->constrained('users')->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            RbacService::seedDefaults();
        }

        if (Schema::hasTable('settings')) {
            $existing = Setting::withTrashed()->firstWhere('key', 'system.teams_enabled');
            if (! $existing) {
                Setting::create([
                    'key' => 'system.teams_enabled',
                    'value' => '1',
                    'group' => 'system',
                    'type' => Setting::TYPE_BOOLEAN,
                    'label' => 'Enable Teams & Workspace Switching',
                    'status' => true,
                ]);
                Setting::flushCache();
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('teams')) {
            Schema::table('teams', function (Blueprint $table) {
                foreach (['deleted_by', 'updated_by', 'created_by'] as $col) {
                    if (Schema::hasColumn('teams', $col)) {
                        $table->dropConstrainedForeignId($col);
                    }
                }
            });
        }
    }
};
