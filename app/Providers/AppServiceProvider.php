<?php

namespace App\Providers;

use App\Models\Setting;
use App\Models\Team;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Pusher\Pusher;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureVite();
        $this->registerBladeDirectives();
        $this->registerBroadcasters();

        Gate::before(function ($user, $ability, $arguments = []) {
            $firstArgument = $arguments[0] ?? null;
            $isTeamSubject = $firstArgument === Team::class || $firstArgument instanceof Team;
            $isTeamAbility = in_array($ability, ['teams.view', 'teams.create', 'teams.edit', 'teams.delete'], true);

            if (($isTeamSubject || $isTeamAbility) && ! Setting::teamsEnabled()) {
                return false;
            }

            if ($user->hasRole('Super Administrator')) {
                return true;
            }

            if ($ability === 'academic_calendar.view' && method_exists($user, 'canAny') && $user->canAny([
                'academic_calendar.create',
                'academic_calendar.edit',
                'academic_calendar.revise',
                'academic_calendar.delete',
                'academic_calendar.export',
                'academic_calendar.import',
                'academic_calendar.download',
            ])) {
                return true;
            }
        });
    }

    /**
     * Register resilient Reverb / WebSocket broadcasters with graceful fallback.
     */
    protected function registerBroadcasters(): void
    {
        Broadcast::extend('reverb', function ($app, $config) {
            if (class_exists(Pusher::class)) {
                $guzzleClient = new GuzzleClient(
                    array_merge(
                        [
                            'connect_timeout' => 10,
                            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
                            'timeout' => 30,
                        ],
                        $config['client_options'] ?? [],
                    )
                );

                $pusher = new Pusher(
                    $config['key'] ?? '',
                    $config['secret'] ?? '',
                    $config['app_id'] ?? '',
                    $config['options'] ?? [],
                    $guzzleClient,
                );

                return new PusherBroadcaster($pusher, $config['jsonp'] ?? false);
            }

            return new NullBroadcaster;
        });
    }

    /**
     * Register Blade directives for localization formatting.
     */
    protected function registerBladeDirectives(): void
    {
        Blade::directive('formatDate', function ($expression) {
            return "<?php echo \App\Support\Format::date($expression); ?>";
        });

        Blade::directive('formatTime', function ($expression) {
            return "<?php echo \App\Support\Format::time($expression); ?>";
        });

        Blade::directive('formatDateTime', function ($expression) {
            return "<?php echo \App\Support\Format::dateTime($expression); ?>";
        });

        Blade::directive('formatCurrency', function ($expression) {
            return "<?php echo \App\Support\Format::currency($expression); ?>";
        });

        Blade::directive('formatNumber', function ($expression) {
            return "<?php echo \App\Support\Format::number($expression); ?>";
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Configure Vite asset and preload tag behaviors.
     */
    protected function configureVite(): void
    {
        Vite::usePreloadTagAttributes(function (string $src, string $url, ?array $chunk, ?array $manifest): array|false {
            if (preg_match('/\.(css|less|sass|scss|styl|stylus|pcss|postcss)(\?[^\.]*)?$/', $url) === 1) {
                return false;
            }

            return [];
        });
    }
}
