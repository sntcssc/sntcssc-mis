<?php

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\BatchCourse;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Section;
use App\Services\Academic\AcademicService;
use App\Services\AcademicImportService;
use App\Services\StudentImportExportService;
use App\Support\Toast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Batch Management')] class extends Component {
    use WithFileUploads, WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $statusFilter = '';

    #[Url(as: 'year')]
    public string $yearFilter = '';

    public string $sortField = 'created_at';
    public string $sortDirection = 'desc';
    public int $perPage = 10;

    // Form Modal state
    public ?int $editingId = null;
    public array $form = [
        'name' => '',
        'code' => '',
        'academic_year' => '',
        'start_date' => '',
        'end_date' => '',
        'status' => 'upcoming',
        'max_students' => '',
        'description' => '',
        'courses' => [], // Array of course IDs offered
    ];

    // Detail Modal state
    public ?int $viewingId = null;
    public ?Batch $viewingBatch = null;

    // Sections Modal state
    public ?int $managingSectionsBatchId = null;
    public array $sectionForm = [
        'course_id' => '',
        'name' => '',
        'code' => '',
        'capacity' => 45,
        'room_number' => '',
        'timing' => '',
        'status' => 'active',
    ];
    public ?int $editingSectionId = null;

    // Delete Modal state
    public ?int $deleteId = null;

    // Course Schedule Modal state
    public ?int $managingScheduleBatchId = null;
    public ?int $editingOfferingCourseId = null;
    public array $offeringForm = [
        'course_id' => '',
        'inauguration_date' => '',
        'inauguration_type' => 'inauguration',
        'mode' => 'offline',
        'start_date' => '',
        'end_date' => '',
        'is_end_date_expected' => false,
        'schedule_label' => '',
        'capacity' => '',
        'fee' => '',
        'status' => 'active',
        'remarks' => '',
        'milestones' => [],
    ];

    // Import Modal state
    public $importFile = null;
    public array $importResult = [];

    public function openImportModal(): void
    {
        $this->authorize('batches.manage');
        $this->importFile = null;
        $this->importResult = [];
        $this->resetErrorBag();
        $this->dispatch('modal-open', name: 'batch-import-modal');
    }

    public function downloadTemplate()
    {
        $this->authorize('batches.manage');

        return AcademicImportService::generateBatchTemplate();
    }

    public function processImport(): void
    {
        $this->authorize('batches.manage');

        $this->validate([
            'importFile' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        try {
            $result = AcademicImportService::importBatches($this->importFile);
            $this->importResult = $result;

            if ($result['imported'] > 0) {
                Toast::dispatch($this, 'success', __(':count batches imported successfully.', ['count' => $result['imported']]));
            } else {
                Toast::dispatch($this, 'warning', __('No batches were imported. Review errors below.'));
            }
        } catch (\Throwable $e) {
            Toast::dispatch($this, 'error', __('Import failed: :error', ['error' => $e->getMessage()]));
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedYearFilter(): void
    {
        $this->resetPage();
    }

    public function sortBy(string $field): void
    {
        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'asc';
        }
    }

    #[Computed]
    public function stats(): array
    {
        return [
            'total' => Batch::count(),
            'active' => Batch::where('status', 'active')->count(),
            'upcoming' => Batch::where('status', 'upcoming')->count(),
            'completed' => Batch::where('status', 'completed')->count(),
            'total_enrollments' => Enrollment::where('status', 'active')->count(),
        ];
    }

    #[Computed]
    public function academicYears(): array
    {
        return Batch::select('academic_year')
            ->distinct()
            ->orderByDesc('academic_year')
            ->pluck('academic_year')
            ->filter()
            ->values()
            ->all();
    }

    #[Computed]
    public function availableCourses()
    {
        return Course::where('status', 'active')->orderBy('name')->get();
    }

    #[Computed]
    public function batches()
    {
        return Batch::query()
            ->with(['courses', 'sections'])
            ->withCount(['enrollments' => fn ($q) => $q->where('status', 'active')])
            ->when($this->search, function (Builder $query) {
                $term = '%'.trim($this->search).'%';
                $query->where(function ($q) use ($term) {
                    $q->where('name', 'like', $term)
                        ->orWhere('code', 'like', $term)
                        ->orWhere('academic_year', 'like', $term)
                        ->orWhere('description', 'like', $term);
                });
            })
            ->when($this->statusFilter, fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->yearFilter, fn ($q) => $q->where('academic_year', $this->yearFilter))
            ->orderBy($this->sortField, $this->sortDirection)
            ->paginate($this->perPage);
    }

    public function create(): void
    {
        $this->authorize('batches.manage');
        $this->editingId = null;
        $currentYear = date('Y');
        $this->form = [
            'name' => ($currentYear + 1).' Batch',
            'code' => 'BATCH-'.($currentYear + 1),
            'academic_year' => (string) ($currentYear + 1),
            'start_date' => ($currentYear + 1).'-01-01',
            'end_date' => ($currentYear + 1).'-12-31',
            'status' => 'upcoming',
            'max_students' => '200',
            'description' => '',
            'courses' => Course::where('status', 'active')->pluck('id')->map(fn ($id) => (string) $id)->all(),
        ];
        $this->dispatch('modal-open', name: 'batch-form-modal');
    }

    public function edit(int $id): void
    {
        $this->authorize('batches.manage');
        $batch = Batch::with('courses')->findOrFail($id);
        $this->editingId = $batch->id;
        $this->form = [
            'name' => $batch->name,
            'code' => $batch->code,
            'academic_year' => $batch->academic_year,
            'start_date' => $batch->start_date ? $batch->start_date->format('Y-m-d') : '',
            'end_date' => $batch->end_date ? $batch->end_date->format('Y-m-d') : '',
            'status' => $batch->status,
            'max_students' => (string) ($batch->max_students ?? ''),
            'description' => $batch->description ?? '',
            'courses' => $batch->courses->pluck('id')->map(fn ($id) => (string) $id)->all(),
        ];
        $this->dispatch('modal-open', name: 'batch-form-modal');
    }

    public function viewDetails(int $id): void
    {
        $this->viewingId = $id;
        $this->viewingBatch = Batch::with(['courses', 'sections', 'enrollments.user', 'enrollments.course', 'enrollments.section'])
            ->withCount(['enrollments' => fn ($q) => $q->where('status', 'active')])
            ->findOrFail($id);
        $this->dispatch('modal-open', name: 'batch-view-modal');
    }

    public function save(): void
    {
        $this->authorize('batches.manage');
        $this->validate([
            'form.name' => 'required|string|max:150',
            'form.code' => 'required|string|max:50|unique:batches,code,'.($this->editingId ?? 'NULL'),
            'form.academic_year' => 'required|string|max:20',
            'form.start_date' => 'nullable|date',
            'form.end_date' => 'nullable|date|after_or_equal:form.start_date',
            'form.status' => 'required|in:upcoming,active,completed,archived',
            'form.max_students' => 'nullable|integer|min:1',
            'form.description' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $data = [
                'name' => $this->form['name'],
                'code' => strtoupper($this->form['code']),
                'academic_year' => $this->form['academic_year'],
                'start_date' => $this->form['start_date'] ?: null,
                'end_date' => $this->form['end_date'] ?: null,
                'status' => $this->form['status'],
                'max_students' => $this->form['max_students'] ? (int) $this->form['max_students'] : null,
                'description' => $this->form['description'] ?: null,
            ];

            if ($this->editingId) {
                $batch = Batch::findOrFail($this->editingId);
                $batch->update($data);

                // Sync courses while preserving existing schedule/fee/capacity metadata
                $courseIds = array_values(array_unique(array_filter(array_map('intval', $this->form['courses']))));
                $existingIds = $batch->courses()->pluck('courses.id')->map(fn ($id) => (int) $id)->all();

                $toAttach = array_diff($courseIds, $existingIds);
                $toDetach = array_diff($existingIds, $courseIds);

                foreach ($toAttach as $cid) {
                    $c = Course::find($cid);
                    if ($c) {
                        BatchCourse::create([
                            'batch_id' => $batch->id,
                            'course_id' => $c->id,
                            'capacity' => $c->capacity,
                            'fee' => $c->fee,
                            'start_date' => $batch->start_date,
                            'end_date' => $batch->end_date,
                            'status' => $batch->status === 'completed' ? 'completed' : 'active',
                        ]);
                    }
                }

                if (! empty($toDetach)) {
                    foreach ($toDetach as $cid) {
                        $activeCount = Enrollment::where('batch_id', $batch->id)
                            ->where('course_id', $cid)
                            ->where('status', 'active')
                            ->count();
                        if ($activeCount === 0) {
                            BatchCourse::where('batch_id', $batch->id)->where('course_id', $cid)->delete();
                        }
                    }
                }

                Toast::dispatch($this, 'success', __('Batch ":name" updated successfully.', ['name' => $batch->name]));
            } else {
                $batch = Batch::create($data);

                // Attach courses
                $courseIds = array_values(array_unique(array_filter(array_map('intval', $this->form['courses']))));
                foreach ($courseIds as $cid) {
                    $c = Course::find($cid);
                    if ($c) {
                        BatchCourse::create([
                            'batch_id' => $batch->id,
                            'course_id' => $c->id,
                            'capacity' => $c->capacity,
                            'fee' => $c->fee,
                            'start_date' => $batch->start_date,
                            'end_date' => $batch->end_date,
                            'status' => $batch->status === 'completed' ? 'completed' : 'active',
                        ]);
                    }
                }

                Toast::dispatch($this, 'success', __('Batch ":name" created successfully.', ['name' => $batch->name]));
            }

            DB::commit();
            $this->dispatch('modal-close', name: 'batch-form-modal');
        } catch (\Throwable $e) {
            DB::rollBack();
            Toast::dispatch($this, 'error', __('Failed to save batch: :err', ['err' => $e->getMessage()]));
        }
    }

    public function manageCourseSchedules(int $batchId, ?int $courseId = null): void
    {
        $this->authorize('batches.manage');
        $this->managingScheduleBatchId = $batchId;
        $this->editingOfferingCourseId = null;
        $this->resetErrorBag();

        if ($courseId) {
            $this->editCourseOffering($courseId);
        }

        $this->dispatch('modal-open', name: 'batch-course-schedules-modal');
    }

    #[Computed]
    public function scheduleBatch(): ?Batch
    {
        if (! $this->managingScheduleBatchId) {
            return null;
        }

        return Batch::with(['courses' => fn ($q) => $q->orderBy('courses.name')])
            ->find($this->managingScheduleBatchId);
    }

    public function editCourseOffering(int $courseId): void
    {
        $this->authorize('batches.manage');
        if (! $this->managingScheduleBatchId) {
            return;
        }

        $offering = BatchCourse::where('batch_id', $this->managingScheduleBatchId)
            ->where('course_id', $courseId)
            ->first();

        $course = Course::findOrFail($courseId);
        $this->editingOfferingCourseId = $courseId;

        $this->offeringForm = [
            'course_id' => (string) $courseId,
            'inauguration_date' => $offering?->inauguration_date?->format('Y-m-d') ?? '',
            'inauguration_type' => $offering?->inauguration_type ?? 'inauguration',
            'mode' => $offering?->mode ?? 'offline',
            'start_date' => $offering?->start_date?->format('Y-m-d') ?? '',
            'end_date' => $offering?->end_date?->format('Y-m-d') ?? '',
            'is_end_date_expected' => (bool) ($offering?->is_end_date_expected ?? false),
            'schedule_label' => $offering?->schedule_label ?? '',
            'capacity' => $offering?->capacity !== null ? (string) $offering->capacity : ($course->capacity !== null ? (string) $course->capacity : ''),
            'fee' => $offering?->fee !== null ? (string) $offering->fee : (string) $course->fee,
            'status' => $offering?->status ?? 'active',
            'remarks' => $offering?->remarks ?? '',
            'milestones' => is_array($offering?->milestones) ? array_values($offering->milestones) : [],
        ];

        $this->resetErrorBag();
    }

    public function cancelOfferingEdit(): void
    {
        $this->editingOfferingCourseId = null;
        $this->resetErrorBag();
    }

    public function addMilestone(): void
    {
        $this->offeringForm['milestones'][] = ['title' => '', 'date' => ''];
    }

    public function removeMilestone(int $index): void
    {
        unset($this->offeringForm['milestones'][$index]);
        $this->offeringForm['milestones'] = array_values($this->offeringForm['milestones']);
    }

    public function saveCourseOffering(): void
    {
        $this->authorize('batches.manage');

        if (! $this->managingScheduleBatchId || ! $this->editingOfferingCourseId) {
            return;
        }

        $this->validate([
            'offeringForm.inauguration_date' => ['nullable', 'date'],
            'offeringForm.inauguration_type' => ['required', 'in:inauguration,orientation,session'],
            'offeringForm.mode' => ['required', 'in:offline,online,hybrid'],
            'offeringForm.start_date' => ['nullable', 'date'],
            'offeringForm.end_date' => ['nullable', 'date', 'after_or_equal:offeringForm.start_date'],
            'offeringForm.is_end_date_expected' => ['boolean'],
            'offeringForm.schedule_label' => ['nullable', 'string', 'max:150'],
            'offeringForm.capacity' => ['nullable', 'integer', 'min:1'],
            'offeringForm.fee' => ['nullable', 'numeric', 'min:0'],
            'offeringForm.status' => ['required', 'in:active,upcoming,completed,inactive'],
            'offeringForm.remarks' => ['nullable', 'string', 'max:500'],
            'offeringForm.milestones' => ['nullable', 'array'],
            'offeringForm.milestones.*.title' => ['required', 'string', 'max:120'],
            'offeringForm.milestones.*.date' => ['nullable', 'date'],
        ]);

        try {
            $batch = Batch::findOrFail($this->managingScheduleBatchId);
            $milestones = collect($this->offeringForm['milestones'] ?? [])
                ->filter(fn ($m) => ! empty(trim((string) ($m['title'] ?? ''))))
                ->map(fn ($m) => [
                    'title' => trim((string) $m['title']),
                    'date' => ! empty($m['date']) ? $m['date'] : null,
                ])
                ->values()
                ->all();

            app(AcademicService::class)->attachCourseToBatch(
                $batch,
                $this->editingOfferingCourseId,
                [
                    'inauguration_date' => $this->offeringForm['inauguration_date'] ?: null,
                    'inauguration_type' => $this->offeringForm['inauguration_type'],
                    'mode' => $this->offeringForm['mode'],
                    'start_date' => $this->offeringForm['start_date'] ?: null,
                    'end_date' => $this->offeringForm['end_date'] ?: null,
                    'is_end_date_expected' => (bool) $this->offeringForm['is_end_date_expected'],
                    'schedule_label' => $this->offeringForm['schedule_label'] ?: null,
                    'capacity' => $this->offeringForm['capacity'] !== '' ? (int) $this->offeringForm['capacity'] : null,
                    'fee' => $this->offeringForm['fee'] !== '' ? (float) $this->offeringForm['fee'] : null,
                    'status' => $this->offeringForm['status'],
                    'remarks' => $this->offeringForm['remarks'] ?: null,
                    'milestones' => ! empty($milestones) ? $milestones : null,
                ],
                auth()->user()
            );

            $this->editingOfferingCourseId = null;
            unset($this->scheduleBatch);

            if ($this->viewingId === $batch->id) {
                $this->viewingBatch = Batch::with(['courses', 'sections', 'enrollments.user', 'enrollments.course', 'enrollments.section'])
                    ->withCount(['enrollments' => fn ($q) => $q->where('status', 'active')])
                    ->find($batch->id);
            }

            Toast::dispatch($this, 'success', __('Course schedule updated and audited successfully.'));
        } catch (\Throwable $e) {
            Toast::dispatch($this, 'error', __('Failed to update course schedule: :err', ['err' => $e->getMessage()]));
        }
    }

    public function manageSections(int $batchId): void
    {
        $this->authorize('batches.manage');
        $this->managingSectionsBatchId = $batchId;
        $batch = Batch::with(['courses', 'sections.course'])->findOrFail($batchId);
        $this->editingSectionId = null;
        $firstCourse = $batch->courses->first();
        $this->sectionForm = [
            'course_id' => $firstCourse ? (string) $firstCourse->id : '',
            'name' => 'Section A',
            'code' => '1',
            'capacity' => 45,
            'room_number' => '',
            'timing' => '',
            'status' => 'active',
        ];
        $this->dispatch('modal-open', name: 'batch-sections-modal');
    }

    public function saveSection(): void
    {
        $this->authorize('batches.manage');
        $this->validate([
            'sectionForm.course_id' => 'required|exists:courses,id',
            'sectionForm.name' => 'required|string|max:100',
            'sectionForm.code' => 'required|string|max:10',
            'sectionForm.capacity' => 'required|integer|min:1',
            'sectionForm.status' => 'required|in:active,full,inactive',
        ]);

        try {
            if ($this->editingSectionId) {
                $section = Section::findOrFail($this->editingSectionId);
                $section->update([
                    'course_id' => (int) $this->sectionForm['course_id'],
                    'name' => $this->sectionForm['name'],
                    'code' => $this->sectionForm['code'],
                    'capacity' => (int) $this->sectionForm['capacity'],
                    'room_number' => $this->sectionForm['room_number'] ?: null,
                    'timing' => $this->sectionForm['timing'] ?: null,
                    'status' => $this->sectionForm['status'],
                ]);
                Toast::dispatch($this, 'success', __('Section updated successfully.'));
            } else {
                Section::create([
                    'batch_id' => $this->managingSectionsBatchId,
                    'course_id' => (int) $this->sectionForm['course_id'],
                    'name' => $this->sectionForm['name'],
                    'code' => $this->sectionForm['code'],
                    'capacity' => (int) $this->sectionForm['capacity'],
                    'room_number' => $this->sectionForm['room_number'] ?: null,
                    'timing' => $this->sectionForm['timing'] ?: null,
                    'status' => $this->sectionForm['status'],
                ]);
                Toast::dispatch($this, 'success', __('Section created successfully.'));
            }

            $this->editingSectionId = null;
            $this->sectionForm['name'] = '';
            $this->sectionForm['code'] = '';
        } catch (\Throwable $e) {
            Toast::dispatch($this, 'error', __('Failed to save section: :err', ['err' => $e->getMessage()]));
        }
    }

    public function editSection(int $sectionId): void
    {
        $this->authorize('batches.manage');
        $section = Section::findOrFail($sectionId);
        $this->editingSectionId = $section->id;
        $this->sectionForm = [
            'course_id' => (string) $section->course_id,
            'name' => $section->name,
            'code' => $section->code,
            'capacity' => $section->capacity,
            'room_number' => $section->room_number ?? '',
            'timing' => $section->timing ?? '',
            'status' => $section->status,
        ];
    }

    public function deleteSection(int $sectionId): void
    {
        $this->authorize('batches.manage');
        $section = Section::findOrFail($sectionId);
        if ($section->enrollments()->where('status', 'active')->exists()) {
            Toast::dispatch($this, 'error', __('Cannot delete section with active student enrollments.'));
            return;
        }

        $section->delete();
        Toast::dispatch($this, 'success', __('Section removed successfully.'));
    }

    public function selectForDelete(int $id): void
    {
        $this->authorize('batches.delete');
        $this->deleteId = $id;
        $this->dispatch('modal-open', name: 'batch-delete-modal');
    }

    public function deleteSelected(): void
    {
        $this->authorize('batches.delete');
        if (! $this->deleteId) {
            return;
        }

        $batch = Batch::findOrFail($this->deleteId);

        // Check if there are active student enrollments
        $enrolledCount = $batch->enrollments()->where('status', 'active')->count();
        if ($enrolledCount > 0) {
            Toast::dispatch($this, 'error', __('Cannot delete batch with :count active student enrollments.', ['count' => $enrolledCount]));
            $this->dispatch('modal-close', name: 'batch-delete-modal');
            return;
        }

        try {
            DB::transaction(function () use ($batch): void {
                $batch->delete();
            });
            Toast::dispatch($this, 'success', __('Batch ":name" deleted successfully.', ['name' => $batch->name]));
            $this->deleteId = null;
            $this->dispatch('modal-close', name: 'batch-delete-modal');
        } catch (\Throwable $e) {
            Toast::dispatch($this, 'error', __('Failed to delete batch: :err', ['err' => $e->getMessage()]));
        }
    }

    public function export(string $format = 'csv')
    {
        $this->authorize('batches.export');
        $batches = Batch::with(['courses', 'sections'])
            ->withCount(['enrollments' => fn ($q) => $q->where('status', 'active')])
            ->get();

        $headers = ['Batch Code', 'Batch Name', 'Academic Year', 'Start Date', 'End Date', 'Courses Offered', 'Sections Count', 'Active Enrollments', 'Capacity', 'Status'];
        $rows = [];

        foreach ($batches as $b) {
            $rows[] = [
                $b->code,
                $b->name,
                $b->academic_year,
                $b->start_date ? $b->start_date->format('Y-m-d') : 'N/A',
                $b->end_date ? $b->end_date->format('Y-m-d') : 'N/A',
                $b->courses->pluck('code')->implode(', ') ?: 'None',
                $b->sections->count(),
                $b->enrollments_count,
                $b->max_students ?? 'Uncapped',
                ucfirst($b->status),
            ];
        }

        $title = 'UPSC Batches Master Report';

        return match (strtolower($format)) {
            'pdf' => StudentImportExportService::exportPdf($title, $headers, $rows, 'Academic Sessions & Batch Master List'),
            'xlsx' => StudentImportExportService::exportExcel('batches-master-report', $headers, $rows),
            default => StudentImportExportService::exportCsv('batches-master-report', $headers, $rows),
        };
    }

    public function resetFilters(): void
    {
        $this->reset(['search', 'statusFilter', 'yearFilter']);
        $this->sortField = 'created_at';
        $this->sortDirection = 'desc';
        $this->resetPage();
    }
}; ?>

<div class="space-y-4 sm:space-y-6 max-w-7xl">
    {{-- Header Section --}}
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <div class="flex items-center gap-3">
                <h1 class="text-2xl font-bold tracking-tight text-foreground flex items-center gap-2">
                    <x-icon name="layers" class="h-6 w-6 text-primary"/>
                    {{ __('Batch Management') }}
                </h1>
                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-secondary text-secondary-foreground">
                    {{ $this->stats['total'] }} {{ __('batches') }}
                </span>
            </div>
            <p class="text-xs text-muted-foreground mt-1">
                {{ __('Manage UPSC academic batches, annual intake calendars, start & end dates, and associated course programmes.') }}
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            {{-- Export Dropdown --}}
            <x-ui.dropdown width="w-48" align="end">
                <x-slot:trigger>
                    <x-ui.button variant="outline" size="sm" class="h-9 gap-1.5">
                        <x-icon name="download" class="h-3.5 w-3.5"/>
                        {{ __('Export') }}
                        <x-icon name="chevron-down" class="h-3 w-3 text-muted-foreground ml-0.5"/>
                    </x-ui.button>
                </x-slot:trigger>
                <x-ui.dropdown.item icon="file-spreadsheet" wire:click="export('xlsx')">{{ __('Export Excel (.xlsx)') }}</x-ui.dropdown.item>
                <x-ui.dropdown.item icon="file-text" wire:click="export('csv')">{{ __('Export CSV (.csv)') }}</x-ui.dropdown.item>
                <x-ui.dropdown.separator/>
                <x-ui.dropdown.item icon="printer" wire:click="export('pdf')">{{ __('Export PDF Report') }}</x-ui.dropdown.item>
            </x-ui.dropdown>

            @canany(['batches.manage', 'batches.import'])
            <x-ui.button type="button" variant="outline" size="sm" class="h-9 gap-1.5" wire:click="openImportModal" x-data x-on:click="$store.modals.open('batch-import-modal')">
                <x-icon name="upload" class="h-3.5 w-3.5"/>
                {{ __('Import') }}
            </x-ui.button>
            @endcanany

            @can('batches.manage')
            <x-ui.button size="sm" class="h-9 gap-1.5" wire:click="create">
                <x-icon name="plus" class="h-4 w-4"/>
                {{ __('Create Batch') }}
            </x-ui.button>
            @endcan
        </div>
    </div>

    {{-- Stats Overview Cards --}}
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 sm:gap-4">
        <div class="p-4 rounded-xl border border-border bg-card shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-muted-foreground">{{ __('Total Batches') }}</span>
                <div class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary/10 text-primary">
                    <x-icon name="layers" class="h-3.5 w-3.5"/>
                </div>
            </div>
            <p class="text-2xl font-bold tracking-tight mt-2 text-foreground">{{ $this->stats['total'] }}</p>
            <p class="text-[11px] text-muted-foreground mt-0.5">{{ __('All academic years') }}</p>
        </div>

        <div class="p-4 rounded-xl border border-border bg-card shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-emerald-600 dark:text-emerald-400">{{ __('Active Batches') }}</span>
                <div class="flex h-7 w-7 items-center justify-center rounded-lg bg-emerald-500/10 text-emerald-500">
                    <x-icon name="check-circle" class="h-3.5 w-3.5"/>
                </div>
            </div>
            <p class="text-2xl font-bold tracking-tight mt-2 text-emerald-600 dark:text-emerald-400">{{ $this->stats['active'] }}</p>
            <p class="text-[11px] text-muted-foreground mt-0.5">{{ __('Ongoing sessions') }}</p>
        </div>

        <div class="p-4 rounded-xl border border-border bg-card shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-sky-600 dark:text-sky-400">{{ __('Upcoming') }}</span>
                <div class="flex h-7 w-7 items-center justify-center rounded-lg bg-sky-500/10 text-sky-500">
                    <x-icon name="clock" class="h-3.5 w-3.5"/>
                </div>
            </div>
            <p class="text-2xl font-bold tracking-tight mt-2 text-sky-600 dark:text-sky-400">{{ $this->stats['upcoming'] }}</p>
            <p class="text-[11px] text-muted-foreground mt-0.5">{{ __('Open for enrollment') }}</p>
        </div>

        <div class="p-4 rounded-xl border border-border bg-card shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-muted-foreground">{{ __('Completed') }}</span>
                <div class="flex h-7 w-7 items-center justify-center rounded-lg bg-secondary text-muted-foreground">
                    <x-icon name="bookmark" class="h-3.5 w-3.5"/>
                </div>
            </div>
            <p class="text-2xl font-bold tracking-tight mt-2 text-foreground">{{ $this->stats['completed'] }}</p>
            <p class="text-[11px] text-muted-foreground mt-0.5">{{ __('Alumni batches') }}</p>
        </div>

        <div class="p-4 rounded-xl border border-border bg-card shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-primary">{{ __('Enrolled Total') }}</span>
                <div class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary/10 text-primary">
                    <x-icon name="users" class="h-3.5 w-3.5"/>
                </div>
            </div>
            <p class="text-2xl font-bold tracking-tight mt-2 text-primary">{{ $this->stats['total_enrollments'] }}</p>
            <p class="text-[11px] text-muted-foreground mt-0.5">{{ __('Active course seats') }}</p>
        </div>
    </div>

    {{-- Filters & Search Toolbar --}}
    <div class="rounded-xl border border-border bg-card p-4 space-y-3 shadow-xs">
        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-3">
            {{-- Search Box with Clear Button --}}
            <div class="relative sm:col-span-2">
                <x-icon name="search" class="absolute left-2.5 top-1/2 -translate-y-1/2 h-3.5 w-3.5 text-muted-foreground pointer-events-none"/>
                <input aria-label="Search" name="search"
                    type="text"
                    wire:model.live.debounce.300ms="search"
                    placeholder="{{ __('Search by batch code, name, year...') }}"
                    class="h-9 w-full rounded-md border border-input bg-transparent pl-8 pr-8 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                />
                @if ($search)
                    <button type="button" wire:click="$set('search', '')" class="absolute right-2.5 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground cursor-pointer">
                        <x-icon name="x" class="h-3.5 w-3.5"/>
                    </button>
                @endif
            </div>

            <select aria-label="Status Filter" name="statusFilter"
                wire:model.live="statusFilter"
                class="h-9 rounded-md border border-input bg-transparent px-3 text-xs shadow-xs outline-none cursor-pointer focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 [&>option]:bg-popover [&>option]:text-popover-foreground"
            >
                <option value="">{{ __('All Statuses') }}</option>
                <option value="active">{{ __('Active') }}</option>
                <option value="upcoming">{{ __('Upcoming') }}</option>
                <option value="completed">{{ __('Completed') }}</option>
                <option value="archived">{{ __('Archived') }}</option>
            </select>

            <select aria-label="Year Filter" name="yearFilter"
                wire:model.live="yearFilter"
                class="h-9 rounded-md border border-input bg-transparent px-3 text-xs shadow-xs outline-none cursor-pointer focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 [&>option]:bg-popover [&>option]:text-popover-foreground"
            >
                <option value="">{{ __('All Academic Years') }}</option>
                @foreach($this->academicYears as $year)
                    <option value="{{ $year }}">{{ $year }}</option>
                @endforeach
            </select>
        </div>

        @if($search || $statusFilter || $yearFilter)
            <div class="flex items-center justify-between pt-2 border-t border-border">
                <span class="text-xs text-muted-foreground">{{ __('Active filters applied') }}</span>
                <button
                    type="button"
                    wire:click="resetFilters"
                    class="text-xs text-primary hover:underline font-medium cursor-pointer"
                >
                    {{ __('Clear all filters') }}
                </button>
            </div>
        @endif
    </div>

    {{-- Batches Data Table --}}
    <div class="rounded-xl border border-border bg-card overflow-hidden shadow-xs">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs border-collapse">
                <thead class="bg-secondary/40 border-b border-border text-[11px] font-semibold text-muted-foreground uppercase tracking-wider">
                    <tr>
                        <th class="px-4 py-3 cursor-pointer select-none" wire:click="sortBy('code')">
                            <div class="flex items-center gap-1">
                                {{ __('Batch Code & Name') }}
                                @if($sortField === 'code')
                                    <x-icon name="{{ $sortDirection === 'asc' ? 'chevron-up' : 'chevron-down' }}" class="h-3 w-3 text-primary" />
                                @endif
                            </div>
                        </th>
                        <th class="px-4 py-3 cursor-pointer select-none" wire:click="sortBy('academic_year')">
                            <div class="flex items-center gap-1">
                                {{ __('Academic Year') }}
                                @if($sortField === 'academic_year')
                                    <x-icon name="{{ $sortDirection === 'asc' ? 'chevron-up' : 'chevron-down' }}" class="h-3 w-3 text-primary" />
                                @endif
                            </div>
                        </th>
                        <th class="px-4 py-3 cursor-pointer select-none" wire:click="sortBy('start_date')">
                            <div class="flex items-center gap-1">
                                {{ __('Duration') }}
                                @if($sortField === 'start_date')
                                    <x-icon name="{{ $sortDirection === 'asc' ? 'chevron-up' : 'chevron-down' }}" class="h-3 w-3 text-primary" />
                                @endif
                            </div>
                        </th>
                        <th class="px-4 py-3">{{ __('Programmes / Courses') }}</th>
                        <th class="px-4 py-3">{{ __('Sections') }}</th>
                        <th class="px-4 py-3">{{ __('Enrolled') }}</th>
                        <th class="px-4 py-3">{{ __('Status') }}</th>
                        <th class="px-4 py-3 text-right">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border text-foreground">
                    @forelse($this->batches as $batch)
                        <tr class="hover:bg-secondary/20 transition-colors">
                            <td class="px-4 py-3">
                                <div class="font-semibold text-foreground flex items-center gap-2">
                                    <span>{{ $batch->name }}</span>
                                    <span class="text-[11px] px-1.5 py-0.5 rounded font-mono font-medium bg-secondary text-secondary-foreground">
                                        {{ $batch->code }}
                                    </span>
                                </div>
                                @if($batch->description)
                                    <p class="text-xs text-muted-foreground truncate max-w-xs mt-0.5">{{ $batch->description }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <span class="font-medium text-foreground">{{ $batch->academic_year }}</span>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                @if($batch->start_date && $batch->end_date)
                                    <div class="text-foreground">{{ $batch->start_date->format('d M Y') }}</div>
                                    <div class="text-muted-foreground text-[10px]">to {{ $batch->end_date->format('d M Y') }}</div>
                                @elseif($batch->start_date)
                                    <div>Starts: {{ $batch->start_date->format('d M Y') }}</div>
                                @else
                                    <span class="text-muted-foreground italic">{{ __('Dates Not Set') }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap gap-1 max-w-xs">
                                    @forelse($batch->courses as $course)
                                        <x-ui.badge color="sky" class="text-[10px]">
                                            {{ $course->code }}
                                        </x-ui.badge>
                                    @empty
                                        <span class="text-xs text-muted-foreground italic">{{ __('No courses assigned') }}</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                <button type="button" wire:click="manageSections({{ $batch->id }})" class="inline-flex items-center gap-1 text-xs text-primary hover:underline cursor-pointer font-medium">
                                    <x-icon name="layers" class="h-3 w-3"/>
                                    {{ $batch->sections->count() }} {{ __('Sections') }}
                                </button>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex items-center gap-1 font-medium">
                                    <span class="text-foreground">{{ $batch->enrollments_count }}</span>
                                    @if($batch->max_students)
                                        <span class="text-muted-foreground text-[11px]">/ {{ $batch->max_students }}</span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                @php
                                    $statusColor = match($batch->status) {
                                        'active' => 'emerald',
                                        'upcoming' => 'sky',
                                        'completed' => 'secondary',
                                        'archived' => 'amber',
                                        default => 'secondary',
                                    };
                                @endphp
                                <x-ui.badge :color="$statusColor" class="text-[10px]">
                                    {{ ucfirst($batch->status) }}
                                </x-ui.badge>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div class="flex items-center justify-end gap-1">
                                    <button type="button" wire:click="viewDetails({{ $batch->id }})" title="{{ __('View Batch Dossier') }}" class="p-1 rounded-md text-muted-foreground hover:text-foreground hover:bg-secondary/50 cursor-pointer transition-colors">
                                        <x-icon name="eye" class="h-4 w-4"/>
                                    </button>

                                    @can('batches.manage')
                                    <button type="button" wire:click="manageCourseSchedules({{ $batch->id }})" title="{{ __('Course Schedules & Dates') }}" class="p-1 rounded-md text-primary hover:text-primary/80 hover:bg-primary/10 cursor-pointer transition-colors">
                                        <x-icon name="calendar-days" class="h-4 w-4"/>
                                    </button>
                                    <button type="button" wire:click="edit({{ $batch->id }})" title="{{ __('Edit Batch') }}" class="p-1 rounded-md text-sky-600 hover:text-sky-700 hover:bg-sky-500/10 cursor-pointer transition-colors">
                                        <x-icon name="edit" class="h-4 w-4"/>
                                    </button>
                                    @endcan

                                    @can('batches.delete')
                                    <button type="button" wire:click="selectForDelete({{ $batch->id }})" title="{{ __('Delete Batch') }}" class="p-1 rounded-md text-rose-600 hover:text-rose-700 hover:bg-rose-500/10 cursor-pointer transition-colors">
                                        <x-icon name="trash" class="h-4 w-4"/>
                                    </button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">
                                <div class="flex flex-col items-center justify-center gap-2">
                                    <x-icon name="layers" class="h-8 w-8 text-muted-foreground/50"/>
                                    <span class="text-sm font-medium">{{ __('No batches found matching criteria') }}</span>
                                    <span class="text-xs text-muted-foreground">{{ __('Try adjusting your search or filters.') }}</span>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="p-3 border-t border-border">
            {{ $this->batches->links() }}
        </div>
    </div>

    {{-- Create / Edit Batch Modal --}}
    <x-ui.modal name="batch-form-modal" max-width="max-w-2xl" :title="$editingId ? __('Edit Batch: :name', ['name' => $form['name']]) : __('Create New Academic Batch')" :description="__('Define academic year, timeline, capacity, and course programmes included under this batch.')">
        <form wire:submit="save" class="space-y-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <x-ui.input
                    wire:model="form.name"
                    :label="__('Batch Name *')"
                    placeholder="e.g. 2026 Batch"
                    required
                />

                <x-ui.input
                    wire:model="form.code"
                    :label="__('Batch Code *')"
                    placeholder="e.g. BATCH-2026"
                    required
                />

                <x-ui.input
                    wire:model="form.academic_year"
                    :label="__('Academic Year *')"
                    placeholder="e.g. 2026"
                    required
                />

                <x-ui.select wire:model="form.status" :label="__('Status *')">
                    <option value="upcoming">{{ __('Upcoming') }}</option>
                    <option value="active">{{ __('Active (Running)') }}</option>
                    <option value="completed">{{ __('Completed') }}</option>
                    <option value="archived">{{ __('Archived') }}</option>
                </x-ui.select>

                <x-ui.input
                    wire:model="form.start_date"
                    type="date"
                    :label="__('Batch Start Date')"
                />

                <x-ui.input
                    wire:model="form.end_date"
                    type="date"
                    :label="__('Batch End Date')"
                />

                <x-ui.input
                    wire:model="form.max_students"
                    type="number"
                    :label="__('Max Intake / Capacity')"
                    placeholder="e.g. 200"
                />
            </div>

            <x-ui.textarea
                wire:model="form.description"
                :label="__('Description / Instructions')"
                placeholder="Brief overview of programmes, schedule, or admission criteria..."
                rows="2"
            />

            {{-- Courses Multi-Select --}}
            <div>
                <span class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Programmes / Courses Offered Under this Batch') }}</span>
                <p class="text-xs text-muted-foreground mb-2">{{ __('Select all UPSC courses conducted under this annual batch.') }}</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-48 overflow-y-auto p-2 border border-border rounded-lg bg-card">
                    @foreach($this->availableCourses as $course)
                        <label class="flex items-center gap-2 p-1.5 hover:bg-secondary/40 rounded cursor-pointer text-xs">
                            <input name="form.courses"
                                type="checkbox"
                                value="{{ $course->id }}"
                                wire:model="form.courses"
                                class="rounded border-input text-primary focus:ring-primary/50"
                            />
                            <div>
                                <span class="font-semibold text-foreground">{{ $course->name }}</span>
                                <span class="text-muted-foreground">({{ $course->code }})</span>
                            </div>
                        </label>
                    @endforeach
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 pt-3 border-t border-border">
                <x-ui.button variant="outline" type="button" x-data x-on:click="$store.modals.close('batch-form-modal')">
                    {{ __('Cancel') }}
                </x-ui.button>
                <x-ui.button type="submit">
                    <x-icon name="save" class="h-3.5 w-3.5 mr-1"/>
                    {{ $editingId ? __('Update Batch') : __('Create Batch') }}
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    {{-- Batch View Dossier Modal --}}
    <x-ui.modal name="batch-view-modal" max-width="max-w-3xl" :title="__('Batch Dossier & Analytics')" :description="__('Full session profile, course attachments, and enrollment statistics.')">
        @if($viewingBatch)
            <div class="space-y-4 max-h-[75vh] overflow-y-auto pr-1">
                <div class="flex items-start justify-between border-b border-border pb-3">
                    <div>
                        <div class="flex items-center gap-2">
                            <h2 class="text-lg font-bold text-foreground">{{ $viewingBatch->name }}</h2>
                            <x-ui.badge color="sky">{{ $viewingBatch->code }}</x-ui.badge>
                        </div>
                        <p class="text-xs text-muted-foreground mt-0.5">
                            {{ __('Academic Year: :year · Status: :status', ['year' => $viewingBatch->academic_year, 'status' => ucfirst($viewingBatch->status)]) }}
                        </p>
                    </div>
                    <div class="text-right">
                        <div class="text-2xl font-bold text-primary">{{ $viewingBatch->enrollments_count }}</div>
                        <div class="text-[10px] text-muted-foreground">{{ __('Enrolled Candidates') }}</div>
                    </div>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 p-3 bg-secondary/20 rounded-lg text-xs">
                    <div>
                        <span class="text-muted-foreground">{{ __('Start Date:') }}</span>
                        <div class="font-semibold mt-0.5">{{ $viewingBatch->start_date ? $viewingBatch->start_date->format('d M Y') : '—' }}</div>
                    </div>
                    <div>
                        <span class="text-muted-foreground">{{ __('End Date:') }}</span>
                        <div class="font-semibold mt-0.5">{{ $viewingBatch->end_date ? $viewingBatch->end_date->format('d M Y') : '—' }}</div>
                    </div>
                    <div>
                        <span class="text-muted-foreground">{{ __('Max Capacity:') }}</span>
                        <div class="font-semibold mt-0.5">{{ $viewingBatch->max_students ?? 'Uncapped' }}</div>
                    </div>
                    <div>
                        <span class="text-muted-foreground">{{ __('Total Sections:') }}</span>
                        <div class="font-semibold mt-0.5">{{ $viewingBatch->sections->count() }}</div>
                    </div>
                </div>

                @if($viewingBatch->description)
                    <div class="text-xs text-foreground bg-secondary/15 p-3 rounded-lg border border-border">
                        <span class="font-semibold text-foreground block mb-1">{{ __('Description & Notes:') }}</span>
                        {{ $viewingBatch->description }}
                    </div>
                @endif

                {{-- Courses Offered Tab --}}
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <h3 class="text-xs font-bold uppercase text-muted-foreground flex items-center gap-1.5">
                            <x-icon name="book-open" class="h-3.5 w-3.5 text-primary" />
                            {{ __('Programmes Conducted (:count)', ['count' => $viewingBatch->courses->count()]) }}
                        </h3>
                        @can('batches.manage')
                            <button
                                type="button"
                                wire:click="manageCourseSchedules({{ $viewingBatch->id }})"
                                class="inline-flex items-center gap-1 text-[11px] font-semibold text-primary hover:underline cursor-pointer"
                            >
                                <x-icon name="calendar-days" class="h-3.5 w-3.5"/>
                                {{ __('Manage Schedules') }}
                            </button>
                        @endcan
                    </div>
                    <div class="grid grid-cols-1 gap-2.5">
                        @forelse($viewingBatch->courses as $c)
                            @php
                                $piv = $c->pivot;
                                $milestones = is_string($piv->milestones) ? json_decode($piv->milestones, true) : ($piv->milestones ?? []);
                                $modeBadge = match($piv->mode ?? 'offline') {
                                    'online' => 'sky',
                                    'hybrid' => 'amber',
                                    default => 'secondary',
                                };
                                $offeringStatusColor = match($piv->status ?? 'active') {
                                    'active' => 'emerald',
                                    'upcoming' => 'sky',
                                    'completed' => 'secondary',
                                    default => 'amber',
                                };
                            @endphp
                            <div class="p-3 border border-border rounded-xl bg-card space-y-2 text-xs">
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-semibold text-foreground">{{ $c->name }}</span>
                                            <x-ui.badge color="sky" class="text-[10px]">{{ $c->code }}</x-ui.badge>
                                            <x-ui.badge :color="$modeBadge" class="text-[10px]">{{ ucfirst($piv->mode ?? 'offline') }}</x-ui.badge>
                                            <x-ui.badge :color="$offeringStatusColor" class="text-[10px]">{{ ucfirst($piv->status ?? 'active') }}</x-ui.badge>
                                        </div>
                                        <div class="text-muted-foreground text-[11px] mt-0.5">
                                            {{ $c->category }} · {{ $c->duration }} ·
                                            <span class="font-medium text-foreground">
                                                {{ $piv->capacity ? __('Cap: :cap', ['cap' => $piv->capacity]) : ($c->capacity ? __('Cap: :cap', ['cap' => $c->capacity]) : __('Unlimited intake')) }}
                                            </span>
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <div class="text-right">
                                            <div class="font-mono font-bold text-emerald-600 dark:text-emerald-400">₹{{ number_format($piv->fee ?? $c->fee, 2) }}</div>
                                            @if($c->has_sections)
                                                <x-ui.badge color="sky" class="text-[9px]">{{ __('Has Sections') }}</x-ui.badge>
                                            @endif
                                        </div>
                                        @can('batches.manage')
                                            <button
                                                type="button"
                                                wire:click="manageCourseSchedules({{ $viewingBatch->id }}, {{ $c->id }})"
                                                title="{{ __('Edit Course Schedule') }}"
                                                class="p-1.5 rounded-lg border border-border text-muted-foreground hover:text-primary hover:border-primary/40 cursor-pointer transition-colors"
                                            >
                                                <x-icon name="edit" class="h-3.5 w-3.5"/>
                                            </button>
                                        @endcan
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 pt-2 border-t border-border/60 text-[11px]">
                                    <div>
                                        <span class="text-muted-foreground">{{ ucfirst($piv->inauguration_type ?? 'inauguration') }}:</span>
                                        <span class="font-semibold text-foreground ml-1">
                                            {{ $piv->inauguration_date ? \Illuminate\Support\Carbon::parse($piv->inauguration_date)->format('d M Y') : '—' }}
                                        </span>
                                    </div>
                                    <div>
                                        <span class="text-muted-foreground">{{ __('Classes Start:') }}</span>
                                        <span class="font-semibold text-foreground ml-1">
                                            {{ $piv->start_date ? \Illuminate\Support\Carbon::parse($piv->start_date)->format('d M Y') : '—' }}
                                        </span>
                                    </div>
                                    <div>
                                        <span class="text-muted-foreground">{{ __('Classes End:') }}</span>
                                        <span class="font-semibold text-foreground ml-1">
                                            @if($piv->end_date)
                                                {{ \Illuminate\Support\Carbon::parse($piv->end_date)->format('d M Y') }}
                                                @if($piv->is_end_date_expected)
                                                    <span class="text-[10px] text-amber-600 dark:text-amber-400 font-medium">({{ __('Expected') }})</span>
                                                @endif
                                            @elseif($piv->schedule_label)
                                                {{ $piv->schedule_label }}
                                            @else
                                                —
                                            @endif
                                        </span>
                                    </div>
                                </div>

                                @if($piv->schedule_label && $piv->end_date)
                                    <div class="text-[11px] text-primary font-medium flex items-center gap-1">
                                        <x-icon name="clock" class="h-3 w-3 shrink-0"/>
                                        <span>{{ $piv->schedule_label }}</span>
                                    </div>
                                @endif

                                @if(! empty($milestones))
                                    <div class="flex flex-wrap gap-1.5 pt-1">
                                        @foreach($milestones as $ms)
                                            <span class="inline-flex items-center gap-1 rounded-md bg-secondary px-2 py-0.5 text-[10px] font-medium text-foreground border border-border">
                                                <x-icon name="calendar-check" class="h-3 w-3 text-primary"/>
                                                <span>{{ $ms['title'] ?? '' }}</span>
                                                @if(! empty($ms['date']))
                                                    <span class="text-muted-foreground">· {{ \Illuminate\Support\Carbon::parse($ms['date'])->format('d M Y') }}</span>
                                                @endif
                                            </span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @empty
                            <div class="text-xs text-muted-foreground italic">{{ __('No courses attached to this batch.') }}</div>
                        @endforelse
                    </div>
                </div>

                {{-- Recent Active Enrollments --}}
                <div>
                    <h3 class="text-xs font-bold uppercase text-muted-foreground mb-2 flex items-center gap-1.5">
                        <x-icon name="users" class="h-3.5 w-3.5 text-primary" />
                        {{ __('Active Student Enrollments (Sample :count)', ['count' => min(5, $viewingBatch->enrollments->count())]) }}
                    </h3>
                    <div class="border border-border rounded-lg overflow-hidden text-xs">
                        <table class="w-full text-left">
                            <thead class="bg-secondary/40 border-b border-border">
                                <tr>
                                    <th class="p-2">{{ __('Student ID') }}</th>
                                    <th class="p-2">{{ __('Student Name') }}</th>
                                    <th class="p-2">{{ __('Course') }}</th>
                                    <th class="p-2">{{ __('Section') }}</th>
                                    <th class="p-2">{{ __('Status') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                @forelse($viewingBatch->enrollments->take(5) as $enr)
                                    <tr>
                                        <td class="p-2 font-mono font-medium">{{ $enr->student_id ?: ($enr->user?->student_id ?? 'N/A') }}</td>
                                        <td class="p-2 font-semibold">{{ $enr->user?->name }}</td>
                                        <td class="p-2">{{ $enr->course?->code }}</td>
                                        <td class="p-2">{{ $enr->section?->name ?? '—' }}</td>
                                        <td class="p-2">
                                            <x-ui.badge color="emerald" class="text-[10px]">{{ ucfirst($enr->status) }}</x-ui.badge>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="p-3 text-center text-muted-foreground">{{ __('No enrollments yet in this batch.') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="flex justify-end pt-2 border-t border-border">
                    <x-ui.button variant="outline" type="button" x-data x-on:click="$store.modals.close('batch-view-modal')">
                        {{ __('Close') }}
                    </x-ui.button>
                </div>
            </div>
        @endif
    </x-ui.modal>

    {{-- Sections Management Modal --}}
    <x-ui.modal name="batch-sections-modal" max-width="max-w-2xl" :title="__('Manage Sections for Batch')" :description="__('Configure optional classroom sections, identifier digits (used for student IDs), and schedules.')">
        <div class="space-y-4">
            {{-- Add/Edit Section Form --}}
            <div class="p-3 bg-secondary/15 rounded-lg border border-border space-y-3">
                <div class="font-semibold text-xs text-foreground">
                    {{ $editingSectionId ? __('Edit Section') : __('Add New Section to this Batch') }}
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <x-ui.select wire:model="sectionForm.course_id" :label="__('Course *')">
                        @foreach($this->availableCourses as $c)
                            <option value="{{ $c->id }}">{{ $c->name }} ({{ $c->code }})</option>
                        @endforeach
                    </x-ui.select>

                    <x-ui.input
                        wire:model="sectionForm.name"
                        :label="__('Section Name *')"
                        placeholder="e.g. Section A"
                        required
                    />

                    <x-ui.input
                        wire:model="sectionForm.code"
                        :label="__('ID Code (e.g. 1 for A, 2 for B) *')"
                        placeholder="e.g. 1"
                        required
                    />

                    <x-ui.input
                        wire:model="sectionForm.capacity"
                        type="number"
                        :label="__('Capacity *')"
                        required
                    />

                    <x-ui.input
                        wire:model="sectionForm.timing"
                        :label="__('Timing / Schedule')"
                        placeholder="Mon–Fri · 08:00–11:00"
                    />

                    <x-ui.input
                        wire:model="sectionForm.room_number"
                        :label="__('Room / Classroom')"
                        placeholder="Hall 1"
                    />
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    @if($editingSectionId)
                        <x-ui.button size="sm" variant="outline" wire:click="$set('editingSectionId', null)">
                            {{ __('Cancel Edit') }}
                        </x-ui.button>
                    @endif
                    <x-ui.button size="sm" wire:click="saveSection">
                        <x-icon name="plus" class="h-3.5 w-3.5 mr-1"/>
                        {{ $editingSectionId ? __('Save Section') : __('Add Section') }}
                    </x-ui.button>
                </div>
            </div>

            {{-- Existing Sections List --}}
            @php
                $managingBatch = $managingSectionsBatchId ? Batch::with('sections.course')->find($managingSectionsBatchId) : null;
            @endphp
            <div>
                <h4 class="text-xs font-bold uppercase text-muted-foreground mb-2">{{ __('Configured Sections') }}</h4>
                <div class="divide-y divide-border border border-border rounded-lg overflow-hidden">
                    @if($managingBatch && $managingBatch->sections->isNotEmpty())
                        @foreach($managingBatch->sections as $sec)
                            <div class="p-3 bg-card flex items-center justify-between text-xs">
                                <div>
                                    <div class="font-bold text-foreground flex items-center gap-2">
                                        <span>{{ $sec->name }}</span>
                                        <span class="px-1.5 py-0.5 rounded bg-primary/10 text-primary font-mono">
                                            Code: {{ $sec->code }}
                                        </span>
                                        <x-ui.badge color="secondary" class="text-[10px]">{{ $sec->course?->code }}</x-ui.badge>
                                    </div>
                                    <div class="text-muted-foreground mt-0.5">
                                        Capacity: {{ $sec->enrolled_count }}/{{ $sec->capacity }} · {{ $sec->timing ?? 'No timing set' }} · {{ $sec->room_number ?? 'No room' }}
                                    </div>
                                </div>
                                <div class="flex items-center gap-1">
                                    <button type="button" wire:click="editSection({{ $sec->id }})" class="p-1 text-sky-600 hover:text-sky-700 cursor-pointer">
                                        <x-icon name="edit" class="h-3.5 w-3.5" />
                                    </button>
                                    <button type="button" wire:click="deleteSection({{ $sec->id }})" class="p-1 text-rose-600 hover:text-rose-700 cursor-pointer">
                                        <x-icon name="trash" class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    @else
                        <div class="p-4 text-center text-xs text-muted-foreground">
                            {{ __('No sections configured for this batch yet. Sections are optional.') }}
                        </div>
                    @endif
                </div>
            </div>

            <div class="flex justify-end pt-2 border-t border-border">
                <x-ui.button variant="outline" type="button" x-data x-on:click="$store.modals.close('batch-sections-modal')">
                    {{ __('Done') }}
                </x-ui.button>
            </div>
        </div>
    </x-ui.modal>

    {{-- Delete Confirmation Modal --}}
    <x-ui.modal name="batch-delete-modal" max-width="max-w-md" :title="__('Confirm Batch Deletion')" :description="__('This action will soft-delete the batch from the system.')">
        <div class="space-y-4">
            <div class="flex items-center gap-3">
                <div class="p-2.5 rounded-full bg-rose-500/10 text-rose-600">
                    <x-icon name="alert-triangle" class="h-6 w-6" />
                </div>
                <div>
                    <p class="text-sm text-muted-foreground">
                        {{ __('Are you sure you want to delete this batch? All historical data will be preserved in audit logs, but active enrollments must be cleared first.') }}
                    </p>
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <x-ui.button variant="outline" type="button" x-data x-on:click="$store.modals.close('batch-delete-modal')">
                    {{ __('Cancel') }}
                </x-ui.button>
                <x-ui.button variant="destructive" wire:click="deleteSelected">
                    <x-icon name="trash" class="h-3.5 w-3.5 mr-1"/>
                    {{ __('Delete Batch') }}
                </x-ui.button>
            </div>
        </div>
    </x-ui.modal>

    {{-- Bulk Import Modal --}}
    <x-ui.modal
        name="batch-import-modal"
        max-width="max-w-lg"
        :title="__('Bulk Import Batches')"
        :description="__('Upload an Excel (.xlsx, .xls) or CSV spreadsheet with batch cohort records.')"
    >
        <div class="space-y-4">
            <div class="p-3 rounded-xl bg-primary/10 border border-primary/20 flex items-start gap-2.5 text-xs text-foreground">
                <x-icon name="info" class="w-4 h-4 text-primary shrink-0 mt-0.5" />
                <div class="space-y-1">
                    <p class="font-semibold">{{ __('Spreadsheet Guidelines:') }}</p>
                    <p class="text-muted-foreground">{{ __('Required columns: Batch Code, Batch Name, Academic Year. Optional: Start Date, End Date, Max Students, Status (active/upcoming/completed/archived), Linked Course Codes, Description.') }}</p>
                    <button type="button" wire:click="downloadTemplate" class="inline-flex items-center gap-1.5 text-xs font-semibold text-primary hover:underline pt-1">
                        <x-icon name="download" class="w-3.5 h-3.5" />
                        <span>{{ __('Download sample Excel template (.xlsx)') }}</span>
                    </button>
                </div>
            </div>

            <div>
                <label for="fld-pages-admin-batches-1" class="block text-xs font-semibold text-foreground mb-1.5">
                    {{ __('Select Spreadsheet File') }} <span class="text-destructive">*</span>
                </label>
                <input id="fld-pages-admin-batches-1" aria-label="Import File" name="importFile"
                    type="file"
                    wire:model="importFile"
                    accept=".xlsx,.xls,.csv"
                    class="w-full text-xs text-muted-foreground file:mr-3 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-semibold file:bg-primary/10 file:text-primary hover:file:bg-primary/20 cursor-pointer border border-input rounded-md bg-background"
                />
                @error('importFile') <span class="text-destructive text-[11px] block mt-1">{{ $message }}</span> @enderror
            </div>

            @if (! empty($importResult))
                <div class="p-3 rounded-xl border {{ $importResult['imported'] > 0 ? 'border-emerald-500/30 bg-emerald-500/10' : 'border-amber-500/30 bg-amber-500/10' }} text-xs space-y-1.5">
                    <div class="flex items-center justify-between font-semibold">
                        <span>{{ __('Import Diagnostics Summary') }}</span>
                        <span class="{{ $importResult['imported'] > 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400' }}">
                            {{ __(':count Batches Imported', ['count' => $importResult['imported']]) }}
                        </span>
                    </div>

                    @if (! empty($importResult['errors']))
                        <ul class="list-disc list-inside space-y-1 max-h-36 overflow-y-auto text-destructive pt-1 border-t border-border/50">
                            @foreach ($importResult['errors'] as $err)
                                <li>{{ $err }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

            <div class="flex items-center justify-end gap-2 pt-4 border-t border-border">
                <x-ui.button type="button" variant="outline" size="sm" x-data x-on:click="$store.modals.close('batch-import-modal')">
                    {{ __('Close') }}
                </x-ui.button>
                <x-ui.button type="button" size="sm" wire:click="processImport" wire:loading.attr="disabled" class="gap-1.5 disabled:opacity-50">
                    <x-icon name="upload" class="h-4 w-4" />
                    <span wire:loading.remove wire:target="processImport">{{ __('Start Import') }}</span>
                    <span wire:loading wire:target="processImport">{{ __('Processing...') }}</span>
                </x-ui.button>
            </div>
        </div>
    </x-ui.modal>

    {{-- Batch Course Schedules Modal --}}
    <x-ui.modal
        name="batch-course-schedules-modal"
        max-width="max-w-3xl"
        :title="$this->scheduleBatch ? __('Course Schedules: :name', ['name' => $this->scheduleBatch->name]) : __('Course Schedules')"
        :description="__('Configure inauguration/orientation dates, class start & end dates, delivery mode, and key milestones for each programme in this batch.')"
    >
        @if($this->scheduleBatch)
            <div class="space-y-4 max-h-[75vh] overflow-y-auto pr-1">
                @if($editingOfferingCourseId)
                    @php
                        $editingCourse = $this->scheduleBatch->courses->firstWhere('id', $editingOfferingCourseId);
                    @endphp
                    <form wire:submit="saveCourseOffering" class="space-y-4 p-4 rounded-xl border border-primary/30 bg-primary/5">
                        <div class="flex items-center justify-between border-b border-border pb-2">
                            <div>
                                <h4 class="text-sm font-bold text-foreground">
                                    {{ $editingCourse?->name }} ({{ $editingCourse?->code }})
                                </h4>
                                <p class="text-[11px] text-muted-foreground">{{ __('Edit batch-specific schedule, dates, and milestones') }}</p>
                            </div>
                            <button type="button" wire:click="cancelOfferingEdit" class="text-xs text-muted-foreground hover:text-foreground cursor-pointer">
                                {{ __('Back to list') }}
                            </button>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label for="fld-pages-admin-batches-2" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Inauguration / Orientation Date') }}</label>
                                <input id="fld-pages-admin-batches-2" aria-label="Inauguration Date" name="offeringForm.inauguration_date" type="date" wire:model="offeringForm.inauguration_date" class="mt-1 h-9 w-full rounded-md border border-input bg-background px-3 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50" />
                                @error('offeringForm.inauguration_date') <span class="text-destructive text-[11px]">{{ $message }}</span> @enderror
                            </div>

                            <div>
                                <label for="fld-pages-admin-batches-3" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Session Type') }}</label>
                                <select id="fld-pages-admin-batches-3" aria-label="Inauguration Type" name="offeringForm.inauguration_type" wire:model="offeringForm.inauguration_type" class="mt-1 h-9 w-full rounded-md border border-input bg-background px-3 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 [&>option]:bg-popover [&>option]:text-popover-foreground">
                                    <option value="inauguration">{{ __('Inauguration') }}</option>
                                    <option value="orientation">{{ __('Orientation') }}</option>
                                    <option value="session">{{ __('Inaugural Session') }}</option>
                                </select>
                            </div>

                            <div>
                                <label for="fld-pages-admin-batches-4" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Delivery Mode') }}</label>
                                <select id="fld-pages-admin-batches-4" aria-label="Mode" name="offeringForm.mode" wire:model="offeringForm.mode" class="mt-1 h-9 w-full rounded-md border border-input bg-background px-3 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 [&>option]:bg-popover [&>option]:text-popover-foreground">
                                    <option value="offline">{{ __('Offline (Classroom)') }}</option>
                                    <option value="online">{{ __('Online') }}</option>
                                    <option value="hybrid">{{ __('Hybrid') }}</option>
                                </select>
                            </div>

                            <div>
                                <label for="fld-pages-admin-batches-5" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Classes Start Date') }}</label>
                                <input id="fld-pages-admin-batches-5" aria-label="Start Date" name="offeringForm.start_date" type="date" wire:model="offeringForm.start_date" class="mt-1 h-9 w-full rounded-md border border-input bg-background px-3 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50" />
                                @error('offeringForm.start_date') <span class="text-destructive text-[11px]">{{ $message }}</span> @enderror
                            </div>

                            <div>
                                <label for="fld-pages-admin-batches-6" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Classes End Date') }}</label>
                                <input id="fld-pages-admin-batches-6" aria-label="End Date" name="offeringForm.end_date" type="date" wire:model="offeringForm.end_date" class="mt-1 h-9 w-full rounded-md border border-input bg-background px-3 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50" />
                                @error('offeringForm.end_date') <span class="text-destructive text-[11px]">{{ $message }}</span> @enderror
                            </div>

                            <div>
                                <label for="fld-pages-admin-batches-7" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Offering Status') }}</label>
                                <select id="fld-pages-admin-batches-7" aria-label="Status" name="offeringForm.status" wire:model="offeringForm.status" class="mt-1 h-9 w-full rounded-md border border-input bg-background px-3 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 [&>option]:bg-popover [&>option]:text-popover-foreground">
                                    <option value="active">{{ __('Active') }}</option>
                                    <option value="upcoming">{{ __('Upcoming') }}</option>
                                    <option value="completed">{{ __('Completed') }}</option>
                                    <option value="inactive">{{ __('Inactive') }}</option>
                                </select>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-center">
                            <label class="flex items-center gap-2 text-xs cursor-pointer pt-2">
                                <input name="offeringForm.is_end_date_expected" type="checkbox" wire:model="offeringForm.is_end_date_expected" class="rounded border-input text-primary focus:ring-primary/50" />
                                <span class="font-medium text-foreground">{{ __('End Date is Expected / Tentative') }}</span>
                            </label>

                            <div>
                                <label for="fld-pages-admin-batches-8" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Capacity Override') }}</label>
                                <input id="fld-pages-admin-batches-8" aria-label="Capacity" name="offeringForm.capacity" type="number" min="1" wire:model="offeringForm.capacity" placeholder="{{ __('Unlimited') }}" class="mt-1 h-9 w-full rounded-md border border-input bg-background px-3 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50" />
                            </div>

                            <div>
                                <label for="fld-pages-admin-batches-9" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Fee Override (₹)') }}</label>
                                <input id="fld-pages-admin-batches-9" aria-label="Fee" name="offeringForm.fee" type="number" step="0.01" min="0" wire:model="offeringForm.fee" class="mt-1 h-9 w-full rounded-md border border-input bg-background px-3 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50" />
                            </div>
                        </div>

                        <div>
                            <label for="fld-pages-admin-batches-10" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Schedule Display Label') }}</label>
                            <input id="fld-pages-admin-batches-10" aria-label="Schedule Label" name="offeringForm.schedule_label" type="text" wire:model="offeringForm.schedule_label" placeholder="{{ __('e.g. Expected April 2027, Orientation expected December 2026') }}" class="mt-1 h-9 w-full rounded-md border border-input bg-background px-3 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50" />
                        </div>

                        {{-- Key Milestones (e.g., 1st Mock Interview, 2nd Mock Interview) --}}
                        <div class="space-y-2">
                            <div class="flex items-center justify-between">
                                <label for="fld-pages-admin-batches-11" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Key Milestones / Mock Interviews') }}</label>
                                <button type="button" wire:click="addMilestone" class="inline-flex items-center gap-1 text-[11px] font-semibold text-primary hover:underline cursor-pointer">
                                    <x-icon name="plus" class="h-3 w-3"/>
                                    {{ __('Add Milestone') }}
                                </button>
                            </div>
                            @forelse($offeringForm['milestones'] as $idx => $ms)
                                <div class="flex items-center gap-2">
                                    <input id="fld-pages-admin-batches-11" aria-label="Title" name="offeringForm.milestones.____idx___.title" type="text" wire:model="offeringForm.milestones.{{ $idx }}.title" placeholder="{{ __('e.g. 1st Mock Interview') }}" class="h-8 flex-1 rounded-md border border-input bg-background px-2.5 text-xs outline-none focus-visible:border-ring" />
                                    <input aria-label="Date" name="offeringForm.milestones.____idx___.date" type="date" wire:model="offeringForm.milestones.{{ $idx }}.date" class="h-8 rounded-md border border-input bg-background px-2.5 text-xs outline-none focus-visible:border-ring" />
                                    <button type="button" wire:click="removeMilestone({{ $idx }})" class="p-1.5 rounded-md text-rose-600 hover:bg-rose-500/10 cursor-pointer" aria-label="{{ __('Remove milestone') }}">
                                        <x-icon name="trash" class="h-3.5 w-3.5"/>
                                    </button>
                                </div>
                            @empty
                                <p class="text-[11px] text-muted-foreground italic">{{ __('No milestones added. Click "Add Milestone" for orientation or mock interview dates.') }}</p>
                            @endforelse
                        </div>

                        <div>
                            <label for="fld-pages-admin-batches-12" class="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">{{ __('Remarks / Notes') }}</label>
                            <textarea id="fld-pages-admin-batches-12" aria-label="Remarks" name="offeringForm.remarks" wire:model="offeringForm.remarks" rows="2" class="mt-1 w-full rounded-md border border-input bg-background px-3 py-2 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"></textarea>
                        </div>

                        <div class="flex items-center justify-end gap-2 pt-2 border-t border-border">
                            <x-ui.button type="button" variant="outline" size="sm" wire:click="cancelOfferingEdit">
                                {{ __('Cancel') }}
                            </x-ui.button>
                            <x-ui.button type="submit" size="sm">
                                <x-icon name="save" class="h-3.5 w-3.5 mr-1"/>
                                {{ __('Save Schedule') }}
                            </x-ui.button>
                        </div>
                    </form>
                @else
                    <div class="space-y-2.5">
                        @forelse($this->scheduleBatch->courses as $course)
                            @php
                                $piv = $course->pivot;
                                $milestones = is_string($piv->milestones) ? json_decode($piv->milestones, true) : ($piv->milestones ?? []);
                            @endphp
                            <div class="p-3 rounded-xl border border-border bg-card flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
                                <div class="space-y-1">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="font-bold text-foreground">{{ $course->name }}</span>
                                        <x-ui.badge color="sky" class="text-[10px]">{{ $course->code }}</x-ui.badge>
                                        <x-ui.badge color="secondary" class="text-[10px]">{{ ucfirst($piv->mode ?? 'offline') }}</x-ui.badge>
                                    </div>
                                    <div class="flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-muted-foreground">
                                        <span>
                                            <strong>{{ ucfirst($piv->inauguration_type ?? 'Inauguration') }}:</strong>
                                            {{ $piv->inauguration_date ? \Illuminate\Support\Carbon::parse($piv->inauguration_date)->format('d M Y') : '—' }}
                                        </span>
                                        <span>
                                            <strong>{{ __('Start:') }}</strong>
                                            {{ $piv->start_date ? \Illuminate\Support\Carbon::parse($piv->start_date)->format('d M Y') : '—' }}
                                        </span>
                                        <span>
                                            <strong>{{ __('End:') }}</strong>
                                            @if($piv->end_date)
                                                {{ \Illuminate\Support\Carbon::parse($piv->end_date)->format('d M Y') }}
                                                @if($piv->is_end_date_expected)
                                                    <span class="text-amber-600 dark:text-amber-400">({{ __('Expected') }})</span>
                                                @endif
                                            @elseif($piv->schedule_label)
                                                {{ $piv->schedule_label }}
                                            @else
                                                —
                                            @endif
                                        </span>
                                    </div>
                                    @if(! empty($milestones))
                                        <div class="flex flex-wrap gap-1 pt-0.5">
                                            @foreach($milestones as $ms)
                                                <span class="inline-flex items-center gap-1 rounded bg-secondary px-1.5 py-0.5 text-[10px] text-foreground">
                                                    {{ $ms['title'] ?? '' }}@if(! empty($ms['date'])) ({{ \Illuminate\Support\Carbon::parse($ms['date'])->format('d M Y') }})@endif
                                                </span>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>

                                <x-ui.button type="button" variant="outline" size="sm" wire:click="editCourseOffering({{ $course->id }})" class="shrink-0">
                                    <x-icon name="edit" class="h-3.5 w-3.5 mr-1"/>
                                    {{ __('Edit Schedule') }}
                                </x-ui.button>
                            </div>
                        @empty
                            <div class="text-center py-6 text-xs text-muted-foreground">
                                {{ __('No courses are attached to this batch yet. Edit the batch to attach courses first.') }}
                            </div>
                        @endforelse
                    </div>
                @endif

                <div class="flex justify-end pt-2 border-t border-border">
                    <x-ui.button type="button" variant="outline" size="sm" x-data x-on:click="$store.modals.close('batch-course-schedules-modal')">
                        {{ __('Close') }}
                    </x-ui.button>
                </div>
            </div>
        @endif
    </x-ui.modal>
</div>
