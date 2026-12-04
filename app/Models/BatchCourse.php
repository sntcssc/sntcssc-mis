<?php

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $batch_id
 * @property int $course_id
 * @property int|null $capacity
 * @property float|null $fee
 * @property Carbon|null $inauguration_date
 * @property string|null $inauguration_type
 * @property string|null $mode
 * @property Carbon|null $start_date
 * @property Carbon|null $end_date
 * @property bool $is_end_date_expected
 * @property string|null $schedule_label
 * @property array<int, array<string, mixed>>|null $milestones
 * @property string $status
 * @property string|null $remarks
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $deleted_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Batch $batch
 * @property-read Course $course
 * @property-read User|null $creator
 * @property-read User|null $updater
 */
class BatchCourse extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $table = 'batch_courses';

    protected $fillable = [
        'batch_id',
        'course_id',
        'capacity',
        'fee',
        'inauguration_date',
        'inauguration_type',
        'mode',
        'start_date',
        'end_date',
        'is_end_date_expected',
        'schedule_label',
        'milestones',
        'status',
        'remarks',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'fee' => 'decimal:2',
            'inauguration_date' => 'date',
            'start_date' => 'date',
            'end_date' => 'date',
            'is_end_date_expected' => 'boolean',
            'milestones' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (BatchCourse $offering): void {
            if (auth()->check() && empty($offering->created_by)) {
                $offering->created_by = auth()->id();
            }
        });

        static::updating(function (BatchCourse $offering): void {
            if (auth()->check()) {
                $offering->updated_by = auth()->id();
            }
        });

        static::deleting(function (BatchCourse $offering): void {
            if (auth()->check() && ! $offering->isForceDeleting() && empty($offering->deleted_by)) {
                $offering->deleted_by = auth()->id();
                $offering->saveQuietly();
            }
        });
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function sections(): HasMany
    {
        return $this->hasMany(Section::class, 'batch_course_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class, 'course_id', 'course_id')
            ->where('batch_id', $this->batch_id);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Compute the current lifecycle phase of this batch-course offering.
     */
    public function schedulePhase(): string
    {
        if ($this->status === 'completed') {
            return 'completed';
        }

        $today = Carbon::today();

        if ($this->end_date && $this->end_date->lt($today) && ! $this->is_end_date_expected) {
            return 'completed';
        }

        if ($this->start_date && $this->start_date->gt($today)) {
            return 'upcoming';
        }

        if ($this->start_date && $this->start_date->lte($today)) {
            return 'ongoing';
        }

        if ($this->inauguration_date && $this->inauguration_date->lte($today)) {
            return 'ongoing';
        }

        return 'upcoming';
    }
}
