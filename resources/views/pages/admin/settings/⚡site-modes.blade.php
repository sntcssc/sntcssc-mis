<?php

use App\Enums\SiteMode;
use App\Enums\SiteModeAccessLevel;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SiteModeAccessRule;
use App\Models\SiteModeLog;
use App\Models\SiteModePolicy;
use App\Services\AuditLogService;
use App\Services\SiteModeService;
use App\Support\Toast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Site Modes & Access Control')] class extends Component {
    use WithPagination;

    public string $activeTab = 'overview'; // overview | policies | rules | logs

    // Non-production guardrails
    public bool $warnNonProduction = true;
    public bool $restrictNonProduction = false;

    // Mode switch confirmation modal
    public bool $showSwitchModal = false;
    public string $pendingMode = 'production';
    public string $switchReason = '';

    // Policy CRUD modal
    public bool $showPolicyModal = false;
    public ?int $editingPolicyId = null;
    public string $policyMode = 'demo';
    public string $policyName = '';
    public string $policyAccessLevel = 'public_with_warning';
    public string $policyWarningTitle = '';
    public string $policyWarningMessage = '';
    public string $policyWarningSeverity = 'warning';
    public string $policyBannerPosition = 'top';
    public bool $policyIsActive = true;
    public bool $policyIsDismissible = false;
    public bool $policyShowEnvBadge = true;
    public bool $policyBlockWrites = false;
    public bool $policyRestrictApi = false;
    public array $policyAllowedRoles = [];
    public string $policyAllowedIpsText = '';
    public string $policyStartsAt = '';
    public string $policyEndsAt = '';

    // Delete / Restore Policy Modals
    public bool $showDeleteModal = false;
    public ?int $deletingPolicyId = null;
    public bool $showRestoreModal = false;
    public ?int $restoringPolicyId = null;
    public bool $showTrashed = false;

    // Bypass token modal
    public bool $showTokenModal = false;
    public string $generatedPlainToken = '';

    // Access Rule CRUD
    public ?int $rulePolicyId = null;
    public string $ruleType = 'invite_code';
    public string $ruleValue = '';
    public string $ruleLabel = '';
    public ?int $ruleMaxUses = null;
    public string $ruleExpiresAt = '';

    // Logs filter
    public string $logEventFilter = '';

    public function mount(): void
    {
        Gate::authorize('site-modes.view');
        $this->warnNonProduction = (bool) Setting::get('site_mode.warn_non_production', true);
        $this->restrictNonProduction = (bool) Setting::get('site_mode.restrict_non_production', false);
        $this->rulePolicyId = SiteModePolicy::query()->orderBy('id')->value('id');
    }

    #[Computed]
    public function currentMode(): SiteMode
    {
        return app(SiteModeService::class)->getCurrentMode();
    }

    #[Computed]
    public function stats(): array
    {
        return [
            'current_mode' => $this->currentMode->label(),
            'app_env' => strtoupper((string) app()->environment()),
            'total_policies' => SiteModePolicy::count(),
            'active_policies' => SiteModePolicy::where('is_active', true)->count(),
            'active_rules' => SiteModeAccessRule::where('is_active', true)->count(),
            'denied_24h' => SiteModeLog::where('event_type', 'access_denied')->where('created_at', '>=', now()->subDay())->count(),
        ];
    }

    #[Computed]
    public function policies()
    {
        return SiteModePolicy::query()
            ->when($this->showTrashed, fn ($q) => $q->withTrashed())
            ->withCount('accessRules')
            ->orderBy('mode')
            ->orderByDesc('is_active')
            ->get();
    }

    #[Computed]
    public function rulesList()
    {
        return SiteModeAccessRule::query()
            ->with('policy:id,name,mode')
            ->latest('id')
            ->get();
    }

    #[Computed]
    public function logs()
    {
        return SiteModeLog::query()
            ->with(['user:id,name,email', 'policy:id,name'])
            ->when($this->logEventFilter !== '', fn ($q) => $q->where('event_type', $this->logEventFilter))
            ->latest('created_at')
            ->paginate(15);
    }

    #[Computed]
    public function roles(): array
    {
        return Role::query()->orderBy('name')->pluck('name')->all();
    }

    public function confirmSwitchMode(string $mode): void
    {
        Gate::authorize('site-modes.switch');
        $this->pendingMode = $mode;
        $this->switchReason = '';
        $this->showSwitchModal = true;
    }

    public function executeSwitchMode(): void
    {
        Gate::authorize('site-modes.switch');

        $this->validate([
            'pendingMode' => ['required', Rule::in(array_column(SiteMode::cases(), 'value'))],
            'switchReason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $mode = SiteMode::from($this->pendingMode);
            app(SiteModeService::class)->switchMode($mode, auth()->id(), $this->switchReason ?: null);
            $this->showSwitchModal = false;
            Toast::dispatch($this, 'success', __('Site mode switched to :mode.', ['mode' => $mode->label()]));
        } catch (\Throwable $e) {
            Log::error('Failed to switch site mode: '.$e->getMessage(), ['exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to switch site mode.'));
        }
    }

    public function saveGuardrails(): void
    {
        Gate::authorize('site-modes.manage');

        try {
            DB::transaction(function (): void {
                Setting::set('site_mode.warn_non_production', $this->warnNonProduction, auth()->id());
                Setting::set('site_mode.restrict_non_production', $this->restrictNonProduction, auth()->id());

                AuditLogService::log(
                    event: 'site_mode_guardrails_updated',
                    description: 'Updated non-production environment guardrails.',
                    newValues: [
                        'warn_non_production' => $this->warnNonProduction,
                        'restrict_non_production' => $this->restrictNonProduction,
                    ],
                    userId: auth()->id()
                );
            });

            Toast::dispatch($this, 'success', __('Non-production guardrails saved.'));
        } catch (\Throwable $e) {
            Log::error('Failed to save guardrails: '.$e->getMessage(), ['exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to save guardrails.'));
        }
    }

    public function openCreatePolicy(): void
    {
        Gate::authorize('site-modes.policies.create');
        $this->resetPolicyForm();
        $this->showPolicyModal = true;
    }

    public function openEditPolicy(int $id): void
    {
        Gate::authorize('site-modes.policies.update');
        $policy = SiteModePolicy::withTrashed()->findOrFail($id);

        $this->editingPolicyId = $policy->id;
        $this->policyMode = $policy->mode->value;
        $this->policyName = $policy->name;
        $this->policyAccessLevel = $policy->access_level->value;
        $this->policyWarningTitle = (string) ($policy->warning_title ?? '');
        $this->policyWarningMessage = (string) $policy->warning_message;
        $this->policyWarningSeverity = (string) ($policy->warning_severity ?? 'warning');
        $this->policyBannerPosition = (string) ($policy->banner_position ?? 'top');
        $this->policyIsActive = (bool) $policy->is_active;
        $this->policyIsDismissible = (bool) $policy->is_dismissible;
        $this->policyShowEnvBadge = (bool) $policy->show_environment_badge;
        $this->policyBlockWrites = (bool) $policy->block_writes_in_demo;
        $this->policyRestrictApi = (bool) $policy->restrict_api;
        $this->policyAllowedRoles = is_array($policy->allowed_roles) ? $policy->allowed_roles : [];
        $this->policyAllowedIpsText = is_array($policy->allowed_ips) ? implode(', ', $policy->allowed_ips) : '';
        $this->policyStartsAt = $policy->starts_at?->format('Y-m-d\TH:i') ?? '';
        $this->policyEndsAt = $policy->ends_at?->format('Y-m-d\TH:i') ?? '';

        $this->showPolicyModal = true;
    }

    public function savePolicy(): void
    {
        Gate::authorize($this->editingPolicyId ? 'site-modes.policies.update' : 'site-modes.policies.create');

        $this->validate([
            'policyMode' => ['required', Rule::in(array_column(SiteMode::cases(), 'value'))],
            'policyName' => ['required', 'string', 'max:150'],
            'policyAccessLevel' => ['required', Rule::in(array_column(SiteModeAccessLevel::cases(), 'value'))],
            'policyWarningTitle' => ['nullable', 'string', 'max:200'],
            'policyWarningMessage' => ['required', 'string', 'max:2000'],
            'policyWarningSeverity' => ['required', Rule::in(['info', 'warning', 'danger', 'amber'])],
            'policyBannerPosition' => ['required', Rule::in(['top', 'bottom', 'floating'])],
        ]);

        try {
            DB::transaction(function (): void {
                $ips = collect(explode(',', $this->policyAllowedIpsText))
                    ->map(fn ($v) => trim($v))
                    ->filter()
                    ->values()
                    ->all();

                $payload = [
                    'mode' => $this->policyMode,
                    'name' => $this->policyName,
                    'access_level' => $this->policyAccessLevel,
                    'warning_title' => $this->policyWarningTitle ?: null,
                    'warning_message' => $this->policyWarningMessage,
                    'warning_severity' => $this->policyWarningSeverity,
                    'banner_position' => $this->policyBannerPosition,
                    'is_active' => $this->policyIsActive,
                    'is_dismissible' => $this->policyIsDismissible,
                    'show_environment_badge' => $this->policyShowEnvBadge,
                    'block_writes_in_demo' => $this->policyBlockWrites,
                    'restrict_api' => $this->policyRestrictApi,
                    'allowed_roles' => $this->policyAllowedRoles ?: null,
                    'allowed_ips' => $ips ?: null,
                    'starts_at' => $this->policyStartsAt ?: null,
                    'ends_at' => $this->policyEndsAt ?: null,
                    'updated_by' => auth()->id(),
                ];

                if ($this->editingPolicyId) {
                    $policy = SiteModePolicy::withTrashed()->findOrFail($this->editingPolicyId);
                    $policy->update($payload);
                } else {
                    $payload['created_by'] = auth()->id();
                    $payload['slug'] = Str::slug($this->policyName).'-'.Str::lower(Str::random(5));
                    SiteModePolicy::create($payload);
                }
            });

            app(SiteModeService::class)->clearCache();
            $this->showPolicyModal = false;
            $this->resetPolicyForm();
            Toast::dispatch($this, 'success', __('Site mode policy saved successfully.'));
        } catch (\Throwable $e) {
            Log::error('Failed to save site mode policy: '.$e->getMessage(), ['exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to save site mode policy.'));
        }
    }

    public function generateBypassToken(int $policyId): void
    {
        Gate::authorize('site-modes.tokens.generate');

        try {
            $policy = SiteModePolicy::findOrFail($policyId);
            $this->generatedPlainToken = app(SiteModeService::class)->generateBypassToken($policy, auth()->id());
            $this->showTokenModal = true;
            Toast::dispatch($this, 'success', __('Bypass token generated. Copy it now; it will not be shown again.'));
        } catch (\Throwable $e) {
            Log::error('Failed to generate bypass token: '.$e->getMessage(), ['exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to generate bypass token.'));
        }
    }

    public function confirmDeletePolicy(int $id): void
    {
        Gate::authorize('site-modes.policies.delete');
        $this->deletingPolicyId = $id;
        $this->showDeleteModal = true;
    }

    public function executeDeletePolicy(): void
    {
        Gate::authorize('site-modes.policies.delete');
        if (! $this->deletingPolicyId) {
            return;
        }

        try {
            DB::transaction(function (): void {
                $policy = SiteModePolicy::withTrashed()->findOrFail($this->deletingPolicyId);
                if ($policy->trashed()) {
                    $policy->forceDelete();
                } else {
                    $policy->delete();
                }
            });

            app(SiteModeService::class)->clearCache();
            $this->showDeleteModal = false;
            $this->deletingPolicyId = null;
            Toast::dispatch($this, 'success', __('Policy removed successfully.'));
        } catch (\Throwable $e) {
            Log::error('Failed to delete policy: '.$e->getMessage(), ['exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to delete policy.'));
        }
    }

    public function confirmRestorePolicy(int $id): void
    {
        Gate::authorize('site-modes.policies.restore');
        $this->restoringPolicyId = $id;
        $this->showRestoreModal = true;
    }

    public function executeRestorePolicy(): void
    {
        Gate::authorize('site-modes.policies.restore');
        if (! $this->restoringPolicyId) {
            return;
        }

        try {
            DB::transaction(function (): void {
                SiteModePolicy::withTrashed()->findOrFail($this->restoringPolicyId)->restore();
            });

            app(SiteModeService::class)->clearCache();
            $this->showRestoreModal = false;
            $this->restoringPolicyId = null;
            Toast::dispatch($this, 'success', __('Policy restored successfully.'));
        } catch (\Throwable $e) {
            Log::error('Failed to restore policy: '.$e->getMessage(), ['exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to restore policy.'));
        }
    }

    public function addAccessRule(): void
    {
        Gate::authorize('site-modes.rules.manage');

        $this->validate([
            'rulePolicyId' => ['required', 'exists:site_mode_policies,id'],
            'ruleType' => ['required', Rule::in(['ip', 'email', 'domain', 'invite_code'])],
            'ruleValue' => ['required', 'string', 'max:255'],
            'ruleLabel' => ['nullable', 'string', 'max:150'],
            'ruleMaxUses' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        try {
            DB::transaction(function (): void {
                SiteModeAccessRule::create([
                    'policy_id' => $this->rulePolicyId,
                    'rule_type' => $this->ruleType,
                    'rule_value' => trim($this->ruleValue),
                    'label' => $this->ruleLabel ?: null,
                    'is_active' => true,
                    'max_uses' => $this->ruleMaxUses ?: null,
                    'expires_at' => $this->ruleExpiresAt ?: null,
                    'created_by' => auth()->id(),
                ]);
            });

            app(SiteModeService::class)->clearCache();
            $this->ruleValue = '';
            $this->ruleLabel = '';
            $this->ruleMaxUses = null;
            $this->ruleExpiresAt = '';
            Toast::dispatch($this, 'success', __('Access rule added.'));
        } catch (\Throwable $e) {
            Log::error('Failed to add access rule: '.$e->getMessage(), ['exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to add access rule.'));
        }
    }

    public function deleteAccessRule(int $ruleId): void
    {
        Gate::authorize('site-modes.rules.manage');

        try {
            DB::transaction(fn () => SiteModeAccessRule::findOrFail($ruleId)->delete());
            app(SiteModeService::class)->clearCache();
            Toast::dispatch($this, 'success', __('Access rule deleted.'));
        } catch (\Throwable $e) {
            Log::error('Failed to delete access rule: '.$e->getMessage(), ['exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to delete access rule.'));
        }
    }

    protected function resetPolicyForm(): void
    {
        $this->editingPolicyId = null;
        $this->policyMode = 'demo';
        $this->policyName = '';
        $this->policyAccessLevel = 'public_with_warning';
        $this->policyWarningTitle = '';
        $this->policyWarningMessage = '';
        $this->policyWarningSeverity = 'warning';
        $this->policyBannerPosition = 'top';
        $this->policyIsActive = true;
        $this->policyIsDismissible = false;
        $this->policyShowEnvBadge = true;
        $this->policyBlockWrites = false;
        $this->policyRestrictApi = false;
        $this->policyAllowedRoles = [];
        $this->policyAllowedIpsText = '';
        $this->policyStartsAt = '';
        $this->policyEndsAt = '';
    }
}; ?>

<div class="space-y-6 max-w-6xl">
    <x-settings-nav active="site-modes"/>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ __('Site Modes & Access Control') }}</h1>
            <p class="text-xs text-muted-foreground mt-1">{{ __('Manage Live Production, Demo, Beta, and Testing modes, environment warning banners, and access restrictions.') }}</p>
        </div>

        @can('site-modes.policies.create')
            <x-ui.button wire:click="openCreatePolicy">
                <x-icon name="plus" class="h-4 w-4 mr-1.5"/>
                {{ __('New Policy') }}
            </x-ui.button>
        @endcan
    </div>

    {{-- KPI Cards --}}
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="rounded-xl border border-border bg-card p-4 shadow-xs">
            <p class="text-xs text-muted-foreground">{{ __('Active Site Mode') }}</p>
            <p class="mt-1 text-lg font-bold text-primary">{{ $this->stats['current_mode'] }}</p>
        </div>
        <div class="rounded-xl border border-border bg-card p-4 shadow-xs">
            <p class="text-xs text-muted-foreground">{{ __('App Environment') }}</p>
            <p class="mt-1 text-lg font-bold">{{ $this->stats['app_env'] }}</p>
        </div>
        <div class="rounded-xl border border-border bg-card p-4 shadow-xs">
            <p class="text-xs text-muted-foreground">{{ __('Active Policies / Rules') }}</p>
            <p class="mt-1 text-lg font-bold">{{ $this->stats['active_policies'] }} / {{ $this->stats['active_rules'] }}</p>
        </div>
        <div class="rounded-xl border border-border bg-card p-4 shadow-xs">
            <p class="text-xs text-muted-foreground">{{ __('Access Denied (24h)') }}</p>
            <p class="mt-1 text-lg font-bold text-rose-600 dark:text-rose-400">{{ $this->stats['denied_24h'] }}</p>
        </div>
    </div>

    {{-- Sub-tabs --}}
    <div class="flex flex-wrap gap-2 border-b border-border pb-2">
        @foreach ([
            'overview' => __('Quick Mode Switcher'),
            'policies' => __('Mode Policies'),
            'rules' => __('Access Rules & Invites'),
            'logs' => __('Access & Audit Logs'),
        ] as $tabKey => $tabLabel)
            <button
                type="button"
                wire:click="$set('activeTab', '{{ $tabKey }}')"
                class="px-3.5 py-2 rounded-lg text-xs font-semibold transition-colors cursor-pointer {{ $activeTab === $tabKey ? 'bg-primary text-primary-foreground' : 'bg-secondary/50 text-muted-foreground hover:text-foreground' }}"
            >
                {{ $tabLabel }}
            </button>
        @endforeach
    </div>

    {{-- Tab 1: Overview & Switcher --}}
    @if ($activeTab === 'overview')
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            @foreach (\App\Enums\SiteMode::cases() as $modeCase)
                @php
                    $isCurrent = $this->currentMode === $modeCase;
                @endphp
                <div class="rounded-xl border p-5 bg-card flex flex-col justify-between gap-4 {{ $isCurrent ? 'border-primary ring-2 ring-primary/20' : 'border-border' }}">
                    <div class="space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-bold uppercase tracking-wider px-2 py-0.5 rounded bg-secondary text-foreground">
                                {{ $modeCase->shortLabel() }}
                            </span>
                            @if ($isCurrent)
                                <span class="text-[11px] font-semibold text-emerald-600 dark:text-emerald-400">
                                    {{ __('Active') }}
                                </span>
                            @endif
                        </div>
                        <h3 class="font-semibold text-sm">{{ $modeCase->label() }}</h3>
                        <p class="text-xs text-muted-foreground leading-relaxed">{{ $modeCase->description() }}</p>
                    </div>

                    @can('site-modes.switch')
                        <x-ui.button
                            :variant="$isCurrent ? 'outline' : 'primary'"
                            size="sm"
                            class="w-full"
                            :disabled="$isCurrent"
                            wire:click="confirmSwitchMode('{{ $modeCase->value }}')"
                        >
                            {{ $isCurrent ? __('Currently Active') : __('Switch to :mode', ['mode' => $modeCase->shortLabel()]) }}
                        </x-ui.button>
                    @endcan
                </div>
            @endforeach
        </div>

        {{-- Non-Production Guardrails --}}
        <div class="rounded-xl border border-border bg-card p-6 space-y-4">
            <div>
                <h2 class="text-base font-semibold">{{ __('Non-Production APP_ENV Guardrails') }}</h2>
                <p class="text-xs text-muted-foreground">{{ __('Automatically display warning banners or require login when APP_ENV is not production (e.g. local, staging, testing).') }}</p>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <label class="flex items-start gap-3 rounded-lg border border-border p-4 cursor-pointer">
                    <input name="warnNonProduction" type="checkbox" wire:model="warnNonProduction" class="mt-0.5 rounded border-border"/>
                    <div>
                        <p class="text-sm font-medium">{{ __('Show Warning Banner in Non-Production') }}</p>
                        <p class="text-xs text-muted-foreground">{{ __('Displays an environment notice whenever APP_ENV is not production.') }}</p>
                    </div>
                </label>

                <label class="flex items-start gap-3 rounded-lg border border-border p-4 cursor-pointer">
                    <input name="restrictNonProduction" type="checkbox" wire:model="restrictNonProduction" class="mt-0.5 rounded border-border"/>
                    <div>
                        <p class="text-sm font-medium">{{ __('Require Auth / Access Code in Non-Production') }}</p>
                        <p class="text-xs text-muted-foreground">{{ __('Blocks anonymous visitors in non-production even when mode is set to Production.') }}</p>
                    </div>
                </label>
            </div>

            @can('site-modes.manage')
                <div class="flex justify-end">
                    <x-ui.button wire:click="saveGuardrails">{{ __('Save Guardrails') }}</x-ui.button>
                </div>
            @endcan
        </div>
    @endif

    {{-- Tab 2: Policies --}}
    @if ($activeTab === 'policies')
        <div class="flex items-center justify-between">
            <label class="inline-flex items-center gap-2 text-xs text-muted-foreground cursor-pointer">
                <input name="showTrashed" type="checkbox" wire:model.live="showTrashed" class="rounded border-border"/>
                {{ __('Show soft-deleted policies') }}
            </label>
        </div>

        <div class="rounded-xl border border-border bg-card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-secondary/50 text-muted-foreground uppercase">
                        <tr>
                            <th class="px-4 py-3">{{ __('Policy') }}</th>
                            <th class="px-4 py-3">{{ __('Mode') }}</th>
                            <th class="px-4 py-3">{{ __('Access Level') }}</th>
                            <th class="px-4 py-3">{{ __('Rules') }}</th>
                            <th class="px-4 py-3">{{ __('Status') }}</th>
                            <th class="px-4 py-3 text-right">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($this->policies as $policy)
                            <tr class="{{ $policy->trashed() ? 'opacity-60' : '' }}">
                                <td class="px-4 py-3">
                                    <p class="font-semibold text-foreground">{{ $policy->name }}</p>
                                    <p class="text-[11px] text-muted-foreground truncate max-w-xs">{{ $policy->warning_message }}</p>
                                </td>
                                <td class="px-4 py-3 font-medium">{{ $policy->mode->label() }}</td>
                                <td class="px-4 py-3">{{ $policy->access_level->label() }}</td>
                                <td class="px-4 py-3">{{ $policy->access_rules_count }}</td>
                                <td class="px-4 py-3">
                                    @if ($policy->trashed())
                                        <span class="px-2 py-0.5 rounded bg-rose-500/10 text-rose-600 font-semibold">{{ __('Deleted') }}</span>
                                    @elseif ($policy->is_active)
                                        <span class="px-2 py-0.5 rounded bg-emerald-500/10 text-emerald-600 font-semibold">{{ __('Active') }}</span>
                                    @else
                                        <span class="px-2 py-0.5 rounded bg-secondary text-muted-foreground">{{ __('Inactive') }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right space-x-1 whitespace-nowrap">
                                    @if (! $policy->trashed())
                                        @can('site-modes.tokens.generate')
                                            <x-ui.button size="xs" variant="outline" wire:click="generateBypassToken({{ $policy->id }})">
                                                {{ __('Token') }}
                                            </x-ui.button>
                                        @endcan
                                        @can('site-modes.policies.update')
                                            <x-ui.button size="xs" variant="outline" wire:click="openEditPolicy({{ $policy->id }})">
                                                {{ __('Edit') }}
                                            </x-ui.button>
                                        @endcan
                                        @can('site-modes.policies.delete')
                                            <x-ui.button size="xs" variant="destructive" wire:click="confirmDeletePolicy({{ $policy->id }})">
                                                {{ __('Delete') }}
                                            </x-ui.button>
                                        @endcan
                                    @else
                                        @can('site-modes.policies.restore')
                                            <x-ui.button size="xs" variant="outline" wire:click="confirmRestorePolicy({{ $policy->id }})">
                                                {{ __('Restore') }}
                                            </x-ui.button>
                                        @endcan
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ __('No policies found.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Tab 3: Access Rules --}}
    @if ($activeTab === 'rules')
        @can('site-modes.rules.manage')
            <div class="rounded-xl border border-border bg-card p-5 space-y-4">
                <h2 class="text-sm font-semibold">{{ __('Add Access Rule / Invite Code') }}</h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                    <select aria-label="Rule Policy Id" name="rulePolicyId" wire:model="rulePolicyId" class="h-10 rounded-lg border border-border bg-background px-3 text-xs">
                        @foreach ($this->policies as $p)
                            <option value="{{ $p->id }}">{{ $p->name }} ({{ $p->mode->shortLabel() }})</option>
                        @endforeach
                    </select>
                    <select aria-label="Rule Type" name="ruleType" wire:model="ruleType" class="h-10 rounded-lg border border-border bg-background px-3 text-xs">
                        <option value="invite_code">{{ __('Invite Code') }}</option>
                        <option value="ip">{{ __('IP / CIDR') }}</option>
                        <option value="email">{{ __('User Email') }}</option>
                        <option value="domain">{{ __('Email Domain') }}</option>
                    </select>
                    <input aria-label="Rule Value" name="ruleValue" type="text" wire:model="ruleValue" placeholder="{{ __('Value (code, IP, email...)') }}" class="h-10 rounded-lg border border-border bg-background px-3 text-xs"/>
                    <input aria-label="Rule Label" name="ruleLabel" type="text" wire:model="ruleLabel" placeholder="{{ __('Label (optional)') }}" class="h-10 rounded-lg border border-border bg-background px-3 text-xs"/>
                    <x-ui.button wire:click="addAccessRule">{{ __('Add Rule') }}</x-ui.button>
                </div>
            </div>
        @endcan

        <div class="rounded-xl border border-border bg-card overflow-hidden">
            <table class="w-full text-left text-xs">
                <thead class="bg-secondary/50 text-muted-foreground uppercase">
                    <tr>
                        <th class="px-4 py-3">{{ __('Policy') }}</th>
                        <th class="px-4 py-3">{{ __('Type') }}</th>
                        <th class="px-4 py-3">{{ __('Value') }}</th>
                        <th class="px-4 py-3">{{ __('Label') }}</th>
                        <th class="px-4 py-3">{{ __('Uses') }}</th>
                        <th class="px-4 py-3 text-right">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->rulesList as $rule)
                        <tr>
                            <td class="px-4 py-3">{{ $rule->policy?->name ?? '—' }}</td>
                            <td class="px-4 py-3 uppercase font-semibold">{{ $rule->rule_type }}</td>
                            <td class="px-4 py-3 font-mono">{{ $rule->rule_value }}</td>
                            <td class="px-4 py-3">{{ $rule->label ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $rule->uses_count }}{{ $rule->max_uses ? ' / '.$rule->max_uses : '' }}</td>
                            <td class="px-4 py-3 text-right">
                                @can('site-modes.rules.manage')
                                    <x-ui.button size="xs" variant="destructive" wire:click="deleteAccessRule({{ $rule->id }})">{{ __('Delete') }}</x-ui.button>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ __('No access rules configured.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif

    {{-- Tab 4: Logs --}}
    @if ($activeTab === 'logs')
        <div class="flex items-center justify-between gap-3">
            <select aria-label="Log Event Filter" name="logEventFilter" wire:model.live="logEventFilter" class="h-9 rounded-lg border border-border bg-background px-3 text-xs">
                <option value="">{{ __('All Events') }}</option>
                <option value="mode_switched">{{ __('Mode Switched') }}</option>
                <option value="access_denied">{{ __('Access Denied') }}</option>
                <option value="write_blocked">{{ __('Demo Write Blocked') }}</option>
                <option value="bypass_unlocked">{{ __('Bypass Unlocked') }}</option>
                <option value="invite_code_used">{{ __('Invite Code Used') }}</option>
                <option value="bypass_failed">{{ __('Invalid Code Attempt') }}</option>
            </select>
        </div>

        <div class="rounded-xl border border-border bg-card overflow-hidden">
            <table class="w-full text-left text-xs">
                <thead class="bg-secondary/50 text-muted-foreground uppercase">
                    <tr>
                        <th class="px-4 py-3">{{ __('Time') }}</th>
                        <th class="px-4 py-3">{{ __('Event') }}</th>
                        <th class="px-4 py-3">{{ __('Mode') }}</th>
                        <th class="px-4 py-3">{{ __('IP / Path') }}</th>
                        <th class="px-4 py-3">{{ __('Description') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->logs as $log)
                        <tr>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $log->created_at?->format('M d, H:i:s') }}</td>
                            <td class="px-4 py-3 font-semibold">{{ $log->event_type }}</td>
                            <td class="px-4 py-3 uppercase">{{ $log->mode }}</td>
                            <td class="px-4 py-3 font-mono">{{ $log->ip_address }} &middot; {{ $log->request_path }}</td>
                            <td class="px-4 py-3">{{ $log->description }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ __('No logs recorded yet.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div>{{ $this->logs->links() }}</div>
    @endif

    {{-- Interactive Confirmation Modal: Switch Site Mode --}}
    <div x-data="{ open: @entangle('showSwitchModal') }" x-show="open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" x-on:keydown.escape.window="open = false">
        <div class="fixed inset-0 bg-black/50" x-on:click="open = false"></div>
        <div class="relative z-10 w-full max-w-md rounded-xl border border-border bg-card p-6 shadow-xl space-y-4">
            <div class="flex items-center justify-between">
                <h3 class="text-base font-semibold">{{ __('Confirm Site Mode Switch') }}</h3>
                <button type="button" x-on:click="open = false" class="text-muted-foreground hover:text-foreground cursor-pointer"><x-icon name="x" class="h-4 w-4"/></button>
            </div>
            <p class="text-sm text-muted-foreground">
                {{ __('You are about to switch the active site mode to :mode.', ['mode' => strtoupper($pendingMode)]) }}
            </p>
            <div>
                <label for="fld-pages-admin-settings-site-modes-1" class="block text-xs font-medium mb-1">{{ __('Audit Reason (Optional)') }}</label>
                <input id="fld-pages-admin-settings-site-modes-1" aria-label="Switch Reason" name="switchReason" type="text" wire:model="switchReason" placeholder="{{ __('e.g. Opening QA UAT window') }}" class="w-full h-10 rounded-lg border border-border bg-background px-3 text-sm"/>
            </div>
            <div class="flex justify-end gap-2">
                <x-ui.button variant="outline" wire:click="$set('showSwitchModal', false)">{{ __('Cancel') }}</x-ui.button>
                <x-ui.button wire:click="executeSwitchMode">{{ __('Confirm Switch') }}</x-ui.button>
            </div>
        </div>
    </div>

    {{-- Policy Create/Edit Modal --}}
    <div x-data="{ open: @entangle('showPolicyModal') }" x-show="open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" x-on:keydown.escape.window="open = false">
        <div class="fixed inset-0 bg-black/50" x-on:click="open = false"></div>
        <div class="relative z-10 w-full max-w-lg max-h-[90vh] overflow-y-auto rounded-xl border border-border bg-card p-6 shadow-xl space-y-4">
            <div class="flex items-center justify-between">
                <h3 class="text-base font-semibold">{{ $editingPolicyId ? __('Edit Site Mode Policy') : __('Create Site Mode Policy') }}</h3>
                <button type="button" x-on:click="open = false" class="text-muted-foreground hover:text-foreground cursor-pointer"><x-icon name="x" class="h-4 w-4"/></button>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label for="fld-pages-admin-settings-site-modes-2" class="block text-xs font-medium mb-1">{{ __('Mode') }}</label>
                    <select id="fld-pages-admin-settings-site-modes-2" aria-label="Policy Mode" name="policyMode" wire:model="policyMode" class="w-full h-10 rounded-lg border border-border bg-background px-3 text-sm">
                        @foreach (\App\Enums\SiteMode::options() as $val => $lbl)
                            <option value="{{ $val }}">{{ $lbl }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="fld-pages-admin-settings-site-modes-3" class="block text-xs font-medium mb-1">{{ __('Access Level') }}</label>
                    <select id="fld-pages-admin-settings-site-modes-3" aria-label="Policy Access Level" name="policyAccessLevel" wire:model="policyAccessLevel" class="w-full h-10 rounded-lg border border-border bg-background px-3 text-sm">
                        @foreach (\App\Enums\SiteModeAccessLevel::options() as $val => $lbl)
                            <option value="{{ $val }}">{{ $lbl }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div>
                <label for="fld-pages-admin-settings-site-modes-4" class="block text-xs font-medium mb-1">{{ __('Policy Name') }}</label>
                <input id="fld-pages-admin-settings-site-modes-4" aria-label="Policy Name" name="policyName" type="text" wire:model="policyName" class="w-full h-10 rounded-lg border border-border bg-background px-3 text-sm"/>
            </div>
            <div>
                <label for="fld-pages-admin-settings-site-modes-5" class="block text-xs font-medium mb-1">{{ __('Warning Title') }}</label>
                <input id="fld-pages-admin-settings-site-modes-5" aria-label="Policy Warning Title" name="policyWarningTitle" type="text" wire:model="policyWarningTitle" class="w-full h-10 rounded-lg border border-border bg-background px-3 text-sm"/>
            </div>
            <div>
                <label for="fld-pages-admin-settings-site-modes-6" class="block text-xs font-medium mb-1">{{ __('Warning Message') }}</label>
                <textarea id="fld-pages-admin-settings-site-modes-6" aria-label="Policy Warning Message" name="policyWarningMessage" wire:model="policyWarningMessage" rows="3" class="w-full rounded-lg border border-border bg-background p-3 text-sm"></textarea>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <label class="flex items-center gap-2 text-xs">
                    <input name="policyIsActive" type="checkbox" wire:model="policyIsActive"/> {{ __('Active') }}
                </label>
                <label class="flex items-center gap-2 text-xs">
                    <input name="policyBlockWrites" type="checkbox" wire:model="policyBlockWrites"/> {{ __('Block Writes in Demo') }}
                </label>
                <label class="flex items-center gap-2 text-xs">
                    <input name="policyIsDismissible" type="checkbox" wire:model="policyIsDismissible"/> {{ __('Dismissible Banner') }}
                </label>
                <label class="flex items-center gap-2 text-xs">
                    <input name="policyShowEnvBadge" type="checkbox" wire:model="policyShowEnvBadge"/> {{ __('Show ENV Badge') }}
                </label>
            </div>
            <div>
                <label for="fld-pages-admin-settings-site-modes-7" class="block text-xs font-medium mb-1">{{ __('Allowed IPs / CIDRs (comma-separated)') }}</label>
                <input id="fld-pages-admin-settings-site-modes-7" aria-label="127.0.0.1, 10.0.0.0/8" name="policyAllowedIpsText" type="text" wire:model="policyAllowedIpsText" placeholder="127.0.0.1, 10.0.0.0/8" class="w-full h-10 rounded-lg border border-border bg-background px-3 text-sm"/>
            </div>
            <div class="flex justify-end gap-2">
                <x-ui.button variant="outline" wire:click="$set('showPolicyModal', false)">{{ __('Cancel') }}</x-ui.button>
                <x-ui.button wire:click="savePolicy">{{ __('Save Policy') }}</x-ui.button>
            </div>
        </div>
    </div>

    {{-- Bypass Token Modal --}}
    <div x-data="{ open: @entangle('showTokenModal') }" x-show="open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" x-on:keydown.escape.window="open = false">
        <div class="fixed inset-0 bg-black/50" x-on:click="open = false"></div>
        <div class="relative z-10 w-full max-w-md rounded-xl border border-border bg-card p-6 shadow-xl space-y-4">
            <h3 class="text-base font-semibold">{{ __('One-Time Bypass Token') }}</h3>
            <p class="text-xs text-muted-foreground">{{ __('Copy this token now. For security, only its cryptographic hash is stored in the database.') }}</p>
            <div class="rounded-lg border border-border bg-secondary/50 p-3 font-mono text-sm font-bold select-all text-center">
                {{ $generatedPlainToken }}
            </div>
            <div class="flex justify-end">
                <x-ui.button wire:click="$set('showTokenModal', false)">{{ __('Done') }}</x-ui.button>
            </div>
        </div>
    </div>

    {{-- Delete / Restore Modals --}}
    <div x-data="{ open: @entangle('showDeleteModal') }" x-show="open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" x-on:keydown.escape.window="open = false">
        <div class="fixed inset-0 bg-black/50" x-on:click="open = false"></div>
        <div class="relative z-10 w-full max-w-md rounded-xl border border-border bg-card p-6 shadow-xl space-y-4">
            <h3 class="text-base font-semibold">{{ __('Delete Policy') }}</h3>
            <p class="text-sm text-muted-foreground">{{ __('Are you sure you want to delete this site mode policy?') }}</p>
            <div class="flex justify-end gap-2">
                <x-ui.button variant="outline" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</x-ui.button>
                <x-ui.button variant="destructive" wire:click="executeDeletePolicy">{{ __('Confirm Delete') }}</x-ui.button>
            </div>
        </div>
    </div>

    <div x-data="{ open: @entangle('showRestoreModal') }" x-show="open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" x-on:keydown.escape.window="open = false">
        <div class="fixed inset-0 bg-black/50" x-on:click="open = false"></div>
        <div class="relative z-10 w-full max-w-md rounded-xl border border-border bg-card p-6 shadow-xl space-y-4">
            <h3 class="text-base font-semibold">{{ __('Restore Policy') }}</h3>
            <p class="text-sm text-muted-foreground">{{ __('Restore this soft-deleted site mode policy?') }}</p>
            <div class="flex justify-end gap-2">
                <x-ui.button variant="outline" wire:click="$set('showRestoreModal', false)">{{ __('Cancel') }}</x-ui.button>
                <x-ui.button wire:click="executeRestorePolicy">{{ __('Restore') }}</x-ui.button>
            </div>
        </div>
    </div>
</div>
