<?php

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AttendanceImportLog extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    public const STATUS_ANALYZED = 'analyzed';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REVERTED = 'reverted';

    protected $fillable = [
        'batch_code',
        'user_type',
        'course_id',
        'batch_id',
        'section_id',
        'file_name',
        'file_path',
        'status',
        'total_rows',
        'valid_rows',
        'error_rows',
        'inserted_count',
        'updated_count',
        'skipped_count',
        'present_count',
        'absent_count',
        'late_count',
        'half_day_count',
        'on_leave_count',
        'holiday_count',
        'calendar_holidays_synced',
        'overwrite_existing',
        'sync_calendar_holidays',
        'analysis_summary',
        'errors_summary',
        'imported_by',
        'confirmed_at',
        'reverted_at',
        'reverted_by',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'overwrite_existing' => 'boolean',
            'sync_calendar_holidays' => 'boolean',
            'analysis_summary' => 'array',
            'errors_summary' => 'array',
            'confirmed_at' => 'datetime',
            'reverted_at' => 'datetime',
        ];
    }

    public static function generateBatchCode(): string
    {
        $year = date('Y');
        $prefix = "ATT-IMP-{$year}-";
        $latest = static::withTrashed()
            ->where('batch_code', 'like', "{$prefix}%")
            ->orderByDesc('id')
            ->value('batch_code');

        $seq = 1;
        if ($latest && preg_match('/-(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }
}
