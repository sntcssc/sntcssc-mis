<?php

namespace Database\Seeders;

use App\Enums\SiteMode;
use App\Enums\SiteModeAccessLevel;
use App\Models\Setting;
use App\Models\SiteModePolicy;
use Illuminate\Database\Seeder;

class SiteModeSeeder extends Seeder
{
    public function run(): void
    {
        Setting::set('site_mode.current', Setting::get('site_mode.current', SiteMode::Production->value));
        Setting::set('site_mode.warn_non_production', (bool) Setting::get('site_mode.warn_non_production', true));
        Setting::set('site_mode.restrict_non_production', (bool) Setting::get('site_mode.restrict_non_production', false));

        $defaults = [
            [
                'mode' => SiteMode::Production,
                'name' => 'Default Production Policy',
                'slug' => 'default-production-policy',
                'is_active' => true,
                'access_level' => SiteModeAccessLevel::PublicWithWarning,
                'warning_title' => 'Production Environment',
                'warning_message' => 'System is operating in Live Production mode.',
                'warning_severity' => 'info',
                'banner_position' => 'top',
                'is_dismissible' => true,
                'show_environment_badge' => false,
                'block_writes_in_demo' => false,
            ],
            [
                'mode' => SiteMode::Demo,
                'name' => 'Default Demo Policy',
                'slug' => 'default-demo-policy',
                'is_active' => true,
                'access_level' => SiteModeAccessLevel::ReadOnlyDemo,
                'warning_title' => 'Demo Mode Active',
                'warning_message' => 'You are exploring a live demonstration environment. Write actions may be restricted and sample data may reset periodically.',
                'warning_severity' => 'warning',
                'banner_position' => 'top',
                'is_dismissible' => false,
                'show_environment_badge' => true,
                'block_writes_in_demo' => true,
            ],
            [
                'mode' => SiteMode::Beta,
                'name' => 'Default Beta Policy',
                'slug' => 'default-beta-policy',
                'is_active' => true,
                'access_level' => SiteModeAccessLevel::PublicWithWarning,
                'warning_title' => 'Beta Preview Active',
                'warning_message' => 'This portal is currently in Beta testing. Some features are experimental and subject to change.',
                'warning_severity' => 'info',
                'banner_position' => 'top',
                'is_dismissible' => true,
                'show_environment_badge' => true,
                'block_writes_in_demo' => false,
            ],
            [
                'mode' => SiteMode::Testing,
                'name' => 'Default Testing Policy',
                'slug' => 'default-testing-policy',
                'is_active' => true,
                'access_level' => SiteModeAccessLevel::AuthenticatedOnly,
                'warning_title' => 'QA & Testing Mode',
                'warning_message' => 'Internal QA & UAT testing mode is active. Public access is restricted to authorized testers and administrators.',
                'warning_severity' => 'danger',
                'banner_position' => 'top',
                'is_dismissible' => false,
                'show_environment_badge' => true,
                'block_writes_in_demo' => false,
            ],
        ];

        foreach ($defaults as $data) {
            SiteModePolicy::withTrashed()->updateOrCreate(
                ['slug' => $data['slug']],
                $data
            );
        }
    }
}
