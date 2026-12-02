<?php

namespace App\Enums;

enum SiteMode: string
{
    case Production = 'production';
    case Demo = 'demo';
    case Beta = 'beta';
    case Testing = 'testing';

    public function label(): string
    {
        return match ($this) {
            self::Production => 'Production (Live)',
            self::Demo => 'Demo Mode',
            self::Beta => 'Beta Mode',
            self::Testing => 'Testing Mode',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Production => 'LIVE',
            self::Demo => 'DEMO',
            self::Beta => 'BETA',
            self::Testing => 'TESTING',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Production => 'Full public live environment with no mode restrictions.',
            self::Demo => 'Interactive demonstration mode with warning banner and optional read-only write protection.',
            self::Beta => 'Pre-release beta environment with early-access warnings and optional access gating.',
            self::Testing => 'Internal QA & UAT testing mode with strict access control and non-production notices.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Production => 'emerald',
            self::Demo => 'amber',
            self::Beta => 'indigo',
            self::Testing => 'rose',
        };
    }

    public function isLive(): bool
    {
        return $this === self::Production;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
