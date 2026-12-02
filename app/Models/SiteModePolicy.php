<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\SiteMode;
use App\Enums\SiteModeAccessLevel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class SiteModePolicy extends Model
{
    use Auditable;
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'mode',
        'name',
        'slug',
        'is_active',
        'access_level',
        'warning_title',
        'warning_message',
        'warning_severity',
        'banner_position',
        'is_dismissible',
        'show_environment_badge',
        'block_writes_in_demo',
        'restrict_api',
        'allowed_roles',
        'allowed_ips',
        'allowed_routes',
        'restricted_routes',
        'bypass_token_hash',
        'bypass_token_hint',
        'starts_at',
        'ends_at',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'bypass_token_hash',
    ];

    protected function casts(): array
    {
        return [
            'mode' => SiteMode::class,
            'access_level' => SiteModeAccessLevel::class,
            'is_active' => 'boolean',
            'is_dismissible' => 'boolean',
            'show_environment_badge' => 'boolean',
            'block_writes_in_demo' => 'boolean',
            'restrict_api' => 'boolean',
            'allowed_roles' => 'array',
            'allowed_ips' => 'array',
            'allowed_routes' => 'array',
            'restricted_routes' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $policy): void {
            if (empty($policy->uuid)) {
                $policy->uuid = (string) Str::uuid();
            }
            if (empty($policy->slug)) {
                $policy->slug = Str::slug($policy->name).'-'.Str::lower(Str::random(5));
            }
        });
    }

    public function accessRules(): HasMany
    {
        return $this->hasMany(SiteModeAccessRule::class, 'policy_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(SiteModeLog::class, 'policy_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isWithinSchedule(): bool
    {
        $now = now();

        if ($this->starts_at && $now->lt($this->starts_at)) {
            return false;
        }

        if ($this->ends_at && $now->gt($this->ends_at)) {
            return false;
        }

        return true;
    }
}
