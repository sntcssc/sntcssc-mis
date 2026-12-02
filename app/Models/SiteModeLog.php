<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Request;

class SiteModeLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'policy_id',
        'user_id',
        'event_type',
        'mode',
        'ip_address',
        'user_agent',
        'request_path',
        'description',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(SiteModePolicy::class, 'policy_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function record(
        string $eventType,
        string $mode,
        ?int $policyId = null,
        ?string $description = null,
        array $metadata = [],
        ?int $userId = null,
    ): ?self {
        try {
            return static::create([
                'policy_id' => $policyId,
                'user_id' => $userId ?? Auth::id(),
                'event_type' => $eventType,
                'mode' => $mode,
                'ip_address' => Request::ip(),
                'user_agent' => Request::userAgent() ? mb_substr((string) Request::userAgent(), 0, 500) : null,
                'request_path' => Request::path() ? mb_substr(Request::path(), 0, 500) : null,
                'description' => $description,
                'metadata' => $metadata ?: null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to record SiteModeLog: '.$e->getMessage());

            return null;
        }
    }
}
