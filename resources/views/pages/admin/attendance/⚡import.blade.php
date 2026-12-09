<?php

use App\Models\AttendanceImportLog;
use App\Models\Batch;
use App\Models\Course;
use App\Models\Section;
use App\Services\Attendance\SmartAttendanceImportService;
use App\Support\Toast;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Smart Attendance Import')] class extends Component {
    use WithFileUploads, WithPagination;

    // Template & Upload Configuration
    public string $userType = 'student';
    public string $batchId = '';
    public string $courseId = '';
    public string $sectionId = '';
    public string $templateDate = '';

    public $importFile = null;
    public bool $overwriteExisting = true;
    public bool $syncCalendarHolidays = true;

    // Pre-Import Analysis State (No DB writes until confirmed)
    public ?array $analysis = null;
    public ?string $storedFilePath = null;
    public string $previewFilter = 'all'; // all, ready, warnings, errors

    // Revert / Archive Modal State
    public ?int $revertingLogId = null;
    public int $perPage = 10;

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function mount(): void
    {
        $user = auth()->user();
        if ($user && ! $user->can('attendance.import') && ! $user->can('attendance.manage') && ! $user->hasRole('Super Administrator')) {
            abort(403, __('Unauthorized: You lack permission to import attendance.'));
        }

        $this->templateDate = now()->toDateString();

        if ($this->userType === 'student' && empty($this->batchId)) {
            $this->batchId = (string) (Batch::latestBatch()?->id ?? '');
        }
    }

    public function updatedUserType(): void
    {
        $this->batchId = $this->userType === 'student'
            ? (string) (Batch::latestBatch()?->id ?? '')
            : '';
        $this->courseId = '';
        $this->sectionId = '';
    }

    #[Computed]
    public function batches()
    {
        return Batch::where('status', '!=', 'archived')->latestFirst()->get();
    }

    #[Computed]
    public function courses()
    {
        return Course::where('status', 'active')->orderBy('name')->get();
    }

    #[Computed]
    public function sections()
    {
        return Section::query()
            ->when($this->batchId, fn ($q) => $q->where('batch_id', (int) $this->batchId))
            ->when($this->courseId, fn ($q) => $q->where('course_id', (int) $this->courseId))
            ->where('status', 'active')
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function filteredPreviewRows(): array
    {
        $rows = $this->analysis['rows'] ?? [];

        return match ($this->previewFilter) {
            'ready' => array_values(array_filter($rows, fn (array $r) => in_array($r['action'], ['insert', 'update'], true))),
            'warnings' => array_values(array_filter($rows, fn (array $r) => ! empty($r['warnings']))),
            'errors' => array_values(array_filter($rows, fn (array $r) => ! empty($r['errors']))),
            default => $rows,
        };
    }

    #[Computed]
    public function importLogs()
    {
        return AttendanceImportLog::with(['importer', 'batch', 'course'])
            ->latest('id')
            ->paginate($this->perPage);
    }

    public function downloadTemplate()
    {
        return SmartAttendanceImportService::downloadTemplate(
            targetType: $this->userType,
            batchId: $this->batchId ? (int) $this->batchId : null,
            courseId: $this->courseId ? (int) $this->courseId : null,
            sectionId: $this->sectionId ? (int) $this->sectionId : null,
            date: $this->templateDate ?: null
        );
    }

    public function analyzeUpload(): void
    {
        $this->validate([
            'importFile' => 'required|file|mimes:xlsx,xls,csv|max:10240',
        ]);

        try {
            $storedPath = $this->importFile->store('attendance_imports', 'local');
            $fullPath = Storage::disk('local')->path($storedPath);

            $this->analysis = SmartAttendanceImportService::analyzeFile($fullPath, [
                'user_type' => $this->userType,
                'overwrite_existing' => $this->overwriteExisting,
                'batch_id' => $this->batchId ? (int) $this->batchId : null,
                'course_id' => $this->courseId ? (int) $this->courseId : null,
                'section_id' => $this->sectionId ? (int) $this->sectionId : null,
            ]);
            $this->storedFilePath = $storedPath;
            $this->previewFilter = 'all';

            Toast::dispatch($this, 'info', __('Analysis complete: :valid valid rows, :errors errors found. Review below before confirming.', [
                'valid' => $this->analysis['stats']['valid_rows'] ?? 0,
                'errors' => $this->analysis['stats']['error_rows'] ?? 0,
            ]));
        } catch (\Throwable $e) {
            $this->analysis = null;
            Toast::dispatch($this, 'error', __('Analysis failed: :msg', ['msg' => $e->getMessage()]));
        }
    }

    public function confirmAndImport(): void
    {
        if (! $this->analysis) {
            return;
        }

        try {
            $log = SmartAttendanceImportService::confirmImport(
                $this->analysis,
                [
                    'overwrite_existing' => $this->overwriteExisting,
                    'sync_calendar_holidays' => $this->syncCalendarHolidays,
                    'batch_id' => $this->batchId ? (int) $this->batchId : null,
                    'course_id' => $this->courseId ? (int) $this->courseId : null,
                    'section_id' => $this->sectionId ? (int) $this->sectionId : null,
                    'stored_file_path' => $this->storedFilePath,
                ],
                auth()->id()
            );

            $this->analysis = null;
            $this->importFile = null;
            $this->storedFilePath = null;
            $this->dispatch('modal-close', name: 'confirm-smart-attendance-import');

            Toast::dispatch($this, 'success', __('Import :code committed: :ins inserted, :upd updated, :hol calendar holidays synced.', [
                'code' => $log->batch_code,
                'ins' => $log->inserted_count,
                'upd' => $log->updated_count,
                'hol' => $log->calendar_holidays_synced,
            ]));
        } catch (\Throwable $e) {
            Toast::dispatch($this, 'error', __('Import failed: :msg', ['msg' => $e->getMessage()]));
        }
    }

    public function syncCalendarsNow(): void
    {
        try {
            $res = SmartAttendanceImportService::syncCalendarsAndHolidays(
                auth()->id(),
                $this->analysis['sheet_holidays'] ?? []
            );

            if ($this->storedFilePath && Storage::disk('local')->exists($this->storedFilePath)) {
                $this->analysis = SmartAttendanceImportService::analyzeFile(
                    Storage::disk('local')->path($this->storedFilePath),
                    [
                        'user_type' => $this->userType,
                        'overwrite_existing' => $this->overwriteExisting,
                        'batch_id' => $this->batchId ? (int) $this->batchId : null,
                        'course_id' => $this->courseId ? (int) $this->courseId : null,
                        'section_id' => $this->sectionId ? (int) $this->sectionId : null,
                    ]
                );
            }

            Toast::dispatch($this, 'success', __('Calendars & Holidays synced: :count entries updated.', [
                'count' => $res['total_synced'],
            ]));
        } catch (\Throwable $e) {
            Toast::dispatch($this, 'error', __('Calendar sync failed: :msg', ['msg' => $e->getMessage()]));
        }
    }

    public function cancelAnalysis(): void
    {
        $this->analysis = null;
        $this->importFile = null;
        $this->storedFilePath = null;
    }

    public function openRevertModal(int $logId): void
    {
        $this->revertingLogId = $logId;
        $this->dispatch('modal-open', name: 'revert-attendance-import-modal');
    }

    public function executeRevertLog(): void
    {
        if (! $this->revertingLogId) {
            return;
        }

        try {
            $log = SmartAttendanceImportService::revertLog($this->revertingLogId, auth()->id());
            $this->revertingLogId = null;
            $this->dispatch('modal-close', name: 'revert-attendance-import-modal');
            Toast::dispatch($this, 'success', __('Import log :code archived.', ['code' => $log->batch_code]));
        } catch (\Throwable $e) {
            Toast::dispatch($this, 'error', __('Failed to archive log: :msg', ['msg' => $e->getMessage()]));
        }
    }
}; ?>

<div class="space-y-6">
    <!-- Header & Sub-Navigation -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 border-b border-border pb-4">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-foreground flex items-center gap-2">
                <x-icon name="upload-cloud" class="w-6 h-6 text-primary" />
                {{ __('Smart Attendance Import') }}
            </h1>
            <p class="text-xs sm:text-sm text-muted-foreground mt-1">
                {{ __('Download predefined student/staff templates, analyze records against Academic Calendars & Holidays, and review full statistics before committing.') }}
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <x-ui.button variant="outline" size="sm" wire:click="syncCalendarsNow" class="h-9 gap-1.5 cursor-pointer">
                <x-icon name="refresh-cw" class="w-4 h-4" />
                {{ __('Sync Calendar Holidays') }}
            </x-ui.button>
        </div>
    </div>

    <!-- Attendance Navigation Tabs -->
    <div class="flex items-center gap-2 overflow-x-auto pb-1 border-b border-border/60">
        <a href="{{ route('admin.attendance.index') }}" wire:navigate class="px-3 py-1.5 text-xs font-medium rounded-lg text-muted-foreground hover:text-foreground hover:bg-muted/50 transition-colors shrink-0">
            {{ __('Overview & Live Feed') }}
        </a>
        <a href="{{ route('admin.attendance.mark') }}" wire:navigate class="px-3 py-1.5 text-xs font-medium rounded-lg text-muted-foreground hover:text-foreground hover:bg-muted/50 transition-colors shrink-0">
            {{ __('Single & Bulk Mark') }}
        </a>
        <a href="{{ route('admin.attendance.reports') }}" wire:navigate class="px-3 py-1.5 text-xs font-medium rounded-lg text-muted-foreground hover:text-foreground hover:bg-muted/50 transition-colors shrink-0">
            {{ __('Monthly Matrix & Reports') }}
        </a>
        <a href="{{ route('admin.attendance.biometric') }}" wire:navigate class="px-3 py-1.5 text-xs font-medium rounded-lg text-muted-foreground hover:text-foreground hover:bg-muted/50 transition-colors shrink-0">
            {{ __('Biometric Machines') }}
        </a>
        <a href="{{ route('admin.attendance.calendar') }}" wire:navigate class="px-3 py-1.5 text-xs font-medium rounded-lg text-muted-foreground hover:text-foreground hover:bg-muted/50 transition-colors shrink-0">
            {{ __('Working Days & Holidays') }}
        </a>
        <a href="{{ route('admin.attendance.import') }}" wire:navigate class="px-3 py-1.5 text-xs font-semibold rounded-lg bg-primary/10 text-primary border border-primary/20 shrink-0">
            {{ __('Smart Import') }}
        </a>
    </div>

    <!-- Step 1 & Step 2 Grid -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <!-- Step 1: Predefined Template Download -->
        <div class="bg-card border border-border rounded-xl p-5 shadow-xs space-y-4">
            <div class="flex items-center justify-between border-b border-border pb-3">
                <div class="flex items-center gap-2">
                    <span class="flex h-6 w-6 items-center justify-center rounded-full bg-primary/15 text-primary text-xs font-bold">1</span>
                    <h2 class="text-sm font-bold text-foreground">{{ __('Download Predefined Template') }}</h2>
                </div>
                <span class="text-[11px] text-muted-foreground">{{ __('Pre-filled Roster (.xlsx)') }}</span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label for="fld-pages-admin-attendance-import-1" class="text-xs font-medium text-foreground mb-1 block">{{ __('Target Audience') }}</label>
                    <select id="fld-pages-admin-attendance-import-1" aria-label="User Type" name="userType" wire:model.live="userType" class="h-9 w-full rounded-md border border-input bg-background px-3 text-xs outline-none">
                        <option value="student">{{ __('Students') }}</option>
                        <option value="staff">{{ __('Staff & Faculty') }}</option>
                    </select>
                </div>

                <div>
                    <label for="fld-pages-admin-attendance-import-2" class="text-xs font-medium text-foreground mb-1 block">{{ __('Default Attendance Date') }}</label>
                    <input id="fld-pages-admin-attendance-import-2" aria-label="Template Date" name="templateDate" type="date" wire:model="templateDate" class="h-9 w-full rounded-md border border-input bg-background px-3 text-xs outline-none" />
                </div>

                @if($userType === 'student')
                    <div>
                        <label for="fld-pages-admin-attendance-import-3" class="text-xs font-medium text-foreground mb-1 block">{{ __('Batch (Optional)') }}</label>
                        <select id="fld-pages-admin-attendance-import-3" aria-label="Batch Id" name="batchId" wire:model.live="batchId" class="h-9 w-full rounded-md border border-input bg-background px-3 text-xs outline-none">
                            <option value="">{{ __('All Batches') }}</option>
                            @foreach($this->batches as $b)
                                <option value="{{ $b->id }}">{{ $b->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="fld-pages-admin-attendance-import-4" class="text-xs font-medium text-foreground mb-1 block">{{ __('Course (Optional)') }}</label>
                        <select id="fld-pages-admin-attendance-import-4" aria-label="Course Id" name="courseId" wire:model.live="courseId" class="h-9 w-full rounded-md border border-input bg-background px-3 text-xs outline-none">
                            <option value="">{{ __('All Courses') }}</option>
                            @foreach($this->courses as $c)
                                <option value="{{ $c->id }}">{{ $c->code }} - {{ $c->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="sm:col-span-2">
                        <label for="fld-pages-admin-attendance-import-5" class="text-xs font-medium text-foreground mb-1 block">{{ __('Section (Optional)') }}</label>
                        <select id="fld-pages-admin-attendance-import-5" aria-label="Section Id" name="sectionId" wire:model="sectionId" class="h-9 w-full rounded-md border border-input bg-background px-3 text-xs outline-none">
                            <option value="">{{ __('All Sections') }}</option>
                            @foreach($this->sections as $s)
                                <option value="{{ $s->id }}">{{ $s->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            </div>

            <div class="pt-2 flex justify-end">
                <x-ui.button type="button" variant="outline" wire:click="downloadTemplate" class="gap-1.5 cursor-pointer">
                    <x-icon name="download" class="w-4 h-4" />
                    {{ __('Download Template (.xlsx)') }}
                </x-ui.button>
            </div>
        </div>

        <!-- Step 2: Upload & Analyze -->
        <div class="bg-card border border-border rounded-xl p-5 shadow-xs space-y-4">
            <div class="flex items-center justify-between border-b border-border pb-3">
                <div class="flex items-center gap-2">
                    <span class="flex h-6 w-6 items-center justify-center rounded-full bg-primary/15 text-primary text-xs font-bold">2</span>
                    <h2 class="text-sm font-bold text-foreground">{{ __('Upload & Analyze Attendance File') }}</h2>
                </div>
                <span class="text-[11px] text-muted-foreground">{{ __('.xlsx, .xls, .csv (Max 10MB)') }}</span>
            </div>

            <form wire:submit="analyzeUpload" class="space-y-4">
                <div>
                    <label for="fld-pages-admin-attendance-import-6" class="text-xs font-medium text-foreground mb-1.5 block">{{ __('Filled Attendance Spreadsheet *') }}</label>
                    <input id="fld-pages-admin-attendance-import-6" aria-label="Import File" name="importFile"
                        type="file"
                        wire:model="importFile"
                        accept=".xlsx,.xls,.csv"
                        class="block w-full text-xs text-muted-foreground file:mr-3 file:py-2 file:px-3 file:rounded-md file:border file:border-border file:text-xs file:font-semibold file:bg-secondary file:text-foreground hover:file:bg-secondary/80 cursor-pointer"
                    />
                    @error('importFile')
                        <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2 p-3 rounded-lg bg-muted/40 border border-border text-xs">
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input name="overwriteExisting" type="checkbox" wire:model="overwriteExisting" class="rounded border-input text-primary focus:ring-ring" />
                        <span class="text-foreground font-medium">{{ __('Overwrite existing attendance records for matching user & date') }}</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input name="syncCalendarHolidays" type="checkbox" wire:model="syncCalendarHolidays" class="rounded border-input text-primary focus:ring-ring" />
                        <span class="text-foreground font-medium">{{ __('Auto-sync Holidays between Sheet, Attendance Holidays & Academic Calendar') }}</span>
                    </label>
                </div>

                <div class="pt-1 flex items-center justify-end gap-2">
                    @if($analysis)
                        <x-ui.button type="button" variant="ghost" wire:click="cancelAnalysis">
                            {{ __('Clear Analysis') }}
                        </x-ui.button>
                    @endif
                    <x-ui.button type="submit" variant="default" class="gap-1.5 cursor-pointer" wire:loading.attr="disabled">
                        <x-icon name="search" class="w-4 h-4" />
                        <span wire:loading.remove wire:target="analyzeUpload">{{ __('Analyze & Review Before Import') }}</span>
                        <span wire:loading wire:target="analyzeUpload">{{ __('Analyzing...') }}</span>
                    </x-ui.button>
                </div>
            </form>
        </div>
    </div>

    <!-- Step 3: Pre-Import Analysis Review & Statistics -->
    @if($analysis)
        @php $st = $analysis['stats']; @endphp
        <div class="bg-card border-2 border-primary/30 rounded-xl p-5 shadow-sm space-y-5">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-border pb-4">
                <div>
                    <h2 class="text-base font-bold text-foreground flex items-center gap-2">
                        <x-icon name="bar-chart-3" class="w-5 h-5 text-primary" />
                        {{ __('Pre-Import Analysis & Review') }}
                        <span class="text-xs font-normal text-muted-foreground">({{ $analysis['file_name'] }})</span>
                    </h2>
                    <p class="text-xs text-muted-foreground mt-0.5">
                        {{ __('No records have been saved yet. Review the statistics, conflicts, and calendar comparison below, then confirm to commit.') }}
                    </p>
                </div>

                <div class="flex items-center gap-2">
                    <x-ui.button
                        type="button"
                        variant="default"
                        x-data
                        x-on:click="$store.modals.open('confirm-smart-attendance-import')"
                        :disabled="($st['valid_rows'] ?? 0) === 0"
                        class="gap-1.5 cursor-pointer bg-emerald-600 hover:bg-emerald-700 text-white"
                    >
                        <x-icon name="check-circle" class="w-4 h-4" />
                        {{ __('Confirm & Commit Import') }} ({{ $st['valid_rows'] ?? 0 }})
                    </x-ui.button>
                </div>
            </div>

            <!-- Analysis KPI Cards -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div class="p-3 rounded-lg border border-border bg-background">
                    <div class="text-[11px] text-muted-foreground uppercase font-semibold">{{ __('Total Rows') }}</div>
                    <div class="text-2xl font-bold text-foreground mt-1">{{ $st['total_rows'] }}</div>
                    <div class="text-[11px] text-muted-foreground mt-0.5">{{ $st['new_records'] }} {{ __('new') }} &bull; {{ $st['existing_updates'] }} {{ __('updates') }}</div>
                </div>
                <div class="p-3 rounded-lg border border-emerald-500/30 bg-emerald-500/5">
                    <div class="text-[11px] text-emerald-700 dark:text-emerald-400 uppercase font-semibold">{{ __('Valid Ready') }}</div>
                    <div class="text-2xl font-bold text-emerald-600 dark:text-emerald-400 mt-1">{{ $st['valid_rows'] }}</div>
                    <div class="text-[11px] text-muted-foreground mt-0.5">{{ $st['existing_skips'] }} {{ __('skipped') }}</div>
                </div>
                <div class="p-3 rounded-lg border border-rose-500/30 bg-rose-500/5">
                    <div class="text-[11px] text-rose-700 dark:text-rose-400 uppercase font-semibold">{{ __('Errors') }}</div>
                    <div class="text-2xl font-bold text-rose-600 dark:text-rose-400 mt-1">{{ $st['error_rows'] }}</div>
                    <div class="text-[11px] text-muted-foreground mt-0.5">{{ __('Will not be imported') }}</div>
                </div>
                <div class="p-3 rounded-lg border border-amber-500/30 bg-amber-500/5">
                    <div class="text-[11px] text-amber-700 dark:text-amber-400 uppercase font-semibold">{{ __('Calendar Warnings') }}</div>
                    <div class="text-2xl font-bold text-amber-600 dark:text-amber-400 mt-1">{{ $st['holiday_conflicts'] + $st['leave_conflicts'] + $st['weekly_off_warnings'] }}</div>
                    <div class="text-[11px] text-muted-foreground mt-0.5">{{ $st['holiday_conflicts'] }} {{ __('holiday') }} &bull; {{ $st['leave_conflicts'] }} {{ __('leave') }}</div>
                </div>
            </div>

            <!-- Status Breakdown Pills -->
            <div class="flex flex-wrap gap-2 text-xs">
                <span class="px-2.5 py-1 rounded-full bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 font-medium">{{ __('Present:') }} {{ $st['present'] }}</span>
                <span class="px-2.5 py-1 rounded-full bg-rose-500/10 text-rose-700 dark:text-rose-300 font-medium">{{ __('Absent:') }} {{ $st['absent'] }}</span>
                <span class="px-2.5 py-1 rounded-full bg-amber-500/10 text-amber-700 dark:text-amber-300 font-medium">{{ __('Late:') }} {{ $st['late'] }}</span>
                <span class="px-2.5 py-1 rounded-full bg-sky-500/10 text-sky-700 dark:text-sky-300 font-medium">{{ __('Half Day:') }} {{ $st['half_day'] }}</span>
                <span class="px-2.5 py-1 rounded-full bg-purple-500/10 text-purple-700 dark:text-purple-300 font-medium">{{ __('On Leave:') }} {{ $st['on_leave'] }}</span>
                <span class="px-2.5 py-1 rounded-full bg-indigo-500/10 text-indigo-700 dark:text-indigo-300 font-medium">{{ __('Holiday:') }} {{ $st['holiday'] }}</span>
                <span class="px-2.5 py-1 rounded-full bg-zinc-500/10 text-zinc-700 dark:text-zinc-300 font-medium">{{ __('Weekly Off:') }} {{ $st['weekly_off'] }}</span>
            </div>

            <!-- Calendar & Holiday Sync Comparison -->
            @if(! empty($analysis['calendar_sync_diff']))
                <div class="p-3.5 rounded-lg border border-indigo-500/30 bg-indigo-500/5 space-y-2">
                    <div class="flex items-center justify-between gap-2">
                        <div class="text-xs font-bold text-indigo-700 dark:text-indigo-300 flex items-center gap-1.5">
                            <x-icon name="calendar-days" class="w-4 h-4" />
                            {{ __('Calendar & Holiday Sync Opportunities Detected') }} ({{ count($analysis['calendar_sync_diff']) }})
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2 text-xs">
                        @foreach($analysis['calendar_sync_diff'] as $diff)
                            <div class="p-2 rounded bg-background border border-border flex items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="font-semibold text-foreground truncate">{{ $diff['title'] }}</div>
                                    <div class="text-[10px] text-muted-foreground">{{ $diff['date'] }} &bull; {{ $diff['source'] }} &rarr; {{ $diff['target'] }}</div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            <!-- Preview Filter Tabs -->
            <div class="flex items-center gap-2 border-b border-border pb-2">
                @foreach(['all' => __('All Rows'), 'ready' => __('Ready'), 'warnings' => __('With Warnings'), 'errors' => __('Errors Only')] as $fKey => $fLabel)
                    <button
                        type="button"
                        wire:click="$set('previewFilter', '{{ $fKey }}')"
                        class="px-3 py-1 rounded-md text-xs font-medium cursor-pointer {{ $previewFilter === $fKey ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground hover:text-foreground' }}"
                    >
                        {{ $fLabel }}
                    </button>
                @endforeach
            </div>

            <!-- Detailed Row Review Table -->
            <div class="overflow-x-auto max-h-96 border border-border rounded-lg">
                <table class="w-full text-left text-xs">
                    <thead class="bg-muted/60 border-b border-border sticky top-0 text-[11px] uppercase text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2">#</th>
                            <th class="px-3 py-2">{{ __('Identifier / Name') }}</th>
                            <th class="px-3 py-2">{{ __('Type') }}</th>
                            <th class="px-3 py-2">{{ __('Date') }}</th>
                            <th class="px-3 py-2">{{ __('Status') }}</th>
                            <th class="px-3 py-2">{{ __('In / Out') }}</th>
                            <th class="px-3 py-2">{{ __('Action') }}</th>
                            <th class="px-3 py-2">{{ __('Validation & Calendar Notes') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse(array_slice($this->filteredPreviewRows, 0, 200) as $r)
                            <tr class="hover:bg-muted/30">
                                <td class="px-3 py-2 font-mono text-muted-foreground">{{ $r['row_no'] }}</td>
                                <td class="px-3 py-2">
                                    <div class="font-semibold text-foreground">{{ $r['user_name'] }}</div>
                                    <div class="text-[10px] font-mono text-muted-foreground">{{ $r['identifier'] }}</div>
                                </td>
                                <td class="px-3 py-2 uppercase text-[10px] font-semibold">{{ $r['user_type'] }}</td>
                                <td class="px-3 py-2 font-mono">{{ $r['date'] ?: '—' }}</td>
                                <td class="px-3 py-2 uppercase text-[10px] font-bold">{{ $r['status'] ?: '—' }}</td>
                                <td class="px-3 py-2 font-mono text-[11px]">
                                    {{ $r['check_in'] ? substr($r['check_in'], 0, 5) : '—' }} / {{ $r['check_out'] ? substr($r['check_out'], 0, 5) : '—' }}
                                </td>
                                <td class="px-3 py-2">
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase {{ match($r['action']) {
                                        'insert' => 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300',
                                        'update' => 'bg-sky-500/15 text-sky-700 dark:text-sky-300',
                                        'skip' => 'bg-zinc-500/15 text-zinc-600 dark:text-zinc-300',
                                        default => 'bg-rose-500/15 text-rose-700 dark:text-rose-300',
                                    } }}">
                                        {{ $r['action'] }}
                                    </span>
                                </td>
                                <td class="px-3 py-2 space-y-0.5">
                                    @foreach($r['errors'] as $err)
                                        <div class="text-[11px] text-rose-600 dark:text-rose-400">{{ $err }}</div>
                                    @endforeach
                                    @foreach($r['warnings'] as $warn)
                                        <div class="text-[11px] text-amber-600 dark:text-amber-400">{{ $warn }}</div>
                                    @endforeach
                                    @if(empty($r['errors']) && empty($r['warnings']))
                                        <span class="text-[11px] text-muted-foreground">{{ __('OK') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="px-4 py-6 text-center text-muted-foreground">{{ __('No rows match the selected filter.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- Step 4: Import History & Audit Trail -->
    <div class="bg-card border border-border rounded-xl overflow-hidden shadow-xs">
        <div class="px-4 py-3 border-b border-border flex items-center justify-between">
            <h2 class="text-sm font-bold text-foreground">{{ __('Attendance Import History') }}</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-muted/50 border-b border-border text-[11px] uppercase text-muted-foreground">
                    <tr>
                        <th class="px-4 py-2.5">{{ __('Batch Code') }}</th>
                        <th class="px-4 py-2.5">{{ __('Type') }}</th>
                        <th class="px-4 py-2.5">{{ __('File') }}</th>
                        <th class="px-4 py-2.5">{{ __('Results') }}</th>
                        <th class="px-4 py-2.5">{{ __('Holidays Synced') }}</th>
                        <th class="px-4 py-2.5">{{ __('Imported By') }}</th>
                        <th class="px-4 py-2.5 text-right">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($this->importLogs as $log)
                        <tr class="hover:bg-muted/30">
                            <td class="px-4 py-2.5 font-mono font-semibold text-foreground">{{ $log->batch_code }}</td>
                            <td class="px-4 py-2.5 uppercase text-[10px] font-bold">{{ $log->user_type }}</td>
                            <td class="px-4 py-2.5 truncate max-w-[180px]">{{ $log->file_name }}</td>
                            <td class="px-4 py-2.5">
                                <span class="text-emerald-600 dark:text-emerald-400 font-semibold">+{{ $log->inserted_count }}</span> /
                                <span class="text-sky-600 dark:text-sky-400 font-semibold">~{{ $log->updated_count }}</span> /
                                <span class="text-rose-600 dark:text-rose-400 font-semibold">!{{ $log->error_rows }}</span>
                            </td>
                            <td class="px-4 py-2.5">{{ $log->calendar_holidays_synced }}</td>
                            <td class="px-4 py-2.5">{{ $log->importer?->name ?? 'System' }}</td>
                            <td class="px-4 py-2.5 text-right">
                                <button
                                    type="button"
                                    wire:click="openRevertModal({{ $log->id }})"
                                    class="p-1 rounded text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/40 cursor-pointer"
                                    title="{{ __('Archive Import Log') }}"
                                >
                                    <x-icon name="trash-2" class="w-3.5 h-3.5" />
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-6 text-center text-muted-foreground">{{ __('No smart attendance imports recorded yet.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($this->importLogs->hasPages())
            <div class="border-t border-border">
                {{ $this->importLogs->links('partials.pagination') }}
            </div>
        @endif
    </div>

    <!-- Confirm Import Interactive Modal -->
    <x-ui.modal
        name="confirm-smart-attendance-import"
        title="{{ __('Confirm Smart Attendance Import') }}"
        description="{{ __('Commit the analyzed attendance records and calendar holiday sync into the live database.') }}"
        maxWidth="md"
    >
        @if($analysis)
            <div class="space-y-4 text-xs">
                <div class="p-3 rounded-lg bg-muted/40 border border-border space-y-1">
                    <div><strong>{{ __('File:') }}</strong> {{ $analysis['file_name'] }}</div>
                    <div><strong>{{ __('New Inserts:') }}</strong> {{ $analysis['stats']['new_records'] ?? 0 }}</div>
                    <div><strong>{{ __('Updates:') }}</strong> {{ $analysis['stats']['existing_updates'] ?? 0 }}</div>
                    <div><strong>{{ __('Skipped / Errors:') }}</strong> {{ ($analysis['stats']['existing_skips'] ?? 0) + ($analysis['stats']['error_rows'] ?? 0) }}</div>
                </div>

                <div class="flex justify-end gap-2 pt-2 border-t border-border">
                    <x-ui.button type="button" variant="outline" x-data x-on:click="$store.modals.close('confirm-smart-attendance-import')">
                        {{ __('Cancel') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="default" wire:click="confirmAndImport" class="bg-emerald-600 hover:bg-emerald-700 text-white cursor-pointer">
                        <x-icon name="check-circle" class="w-4 h-4 mr-1.5" />
                        {{ __('Confirm & Import') }}
                    </x-ui.button>
                </div>
            </div>
        @endif
    </x-ui.modal>

    <!-- Archive Import Log Interactive Modal -->
    <x-ui.modal
        name="revert-attendance-import-modal"
        title="{{ __('Archive Attendance Import Log') }}"
        description="{{ __('Soft-delete this import batch log from the active history.') }}"
        maxWidth="sm"
    >
        <div class="flex justify-end gap-2 pt-3">
            <x-ui.button type="button" variant="outline" x-data x-on:click="$store.modals.close('revert-attendance-import-modal')">
                {{ __('Cancel') }}
            </x-ui.button>
            <x-ui.button type="button" variant="destructive" wire:click="executeRevertLog" class="cursor-pointer">
                {{ __('Archive Log') }}
            </x-ui.button>
        </div>
    </x-ui.modal>
</div>
