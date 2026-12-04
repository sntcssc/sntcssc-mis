<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Course;
use App\Models\CourseWithdrawalRequest;
use App\Models\Enrollment;
use App\Models\HostelExtensionRequest;
use App\Models\LeaveApplication;
use App\Models\LibraryDeposit;
use App\Models\OptionalSubjectChangeRequest;
use App\Models\PaymentTransaction;
use App\Models\ProfileUpdateRequest;
use App\Models\Section;
use App\Models\StudentFeeInvoice;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardStatsService
{
    /**
     * Get cached sidebar badge counts for the given user to avoid running
     * 10+ uncached COUNT(*) queries on every page load.
     *
     * @return array<string, int>
     */
    public static function sidebarBadges(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $cacheKey = 'sidebar_badges:user:'.$user->id;

        return Cache::remember($cacheKey, 30, function () use ($user): array {
            $isSuperAdmin = $user->hasRole('Super Administrator');
            $isAdmin = $isSuperAdmin || $user->hasRole('Administrator');

            return [
                'open_tickets' => $user->openTicketsCount(),
                'pending_profile_requests' => ($isSuperAdmin || $user->can('students.view'))
                    ? ProfileUpdateRequest::where('status', 'pending')->count()
                    : 0,
                'pending_withdrawals' => ($isSuperAdmin || $user->can('withdrawals.view'))
                    ? CourseWithdrawalRequest::where('status', 'pending')->count()
                    : 0,
                'pending_offline_payments' => ($isSuperAdmin || $user->can('payments.verify'))
                    ? PaymentTransaction::where('is_offline', true)->where('status', 'under_review')->count()
                    : 0,
                'pending_library_refunds' => ($isSuperAdmin || $user->can('library_deposit.manage'))
                    ? LibraryDeposit::where('status', 'refund_requested')->count()
                    : 0,
                'pending_leaves' => ($isSuperAdmin || $user->can('leaves.manage'))
                    ? LeaveApplication::where('status', 'pending')->count()
                    : 0,
                'pending_hostel_requests' => ($isSuperAdmin || $user->can('hostel.requests.manage'))
                    ? HostelExtensionRequest::where('status', 'pending')->count()
                    : 0,
                'pending_optional_subjects' => ($isAdmin || $user->can('optional_subjects.requests'))
                    ? OptionalSubjectChangeRequest::where('status', 'pending')->count()
                    : 0,
                'unread_chat' => ($isSuperAdmin || $user->can('chat.access'))
                    ? $user->unreadChatMessagesCount()
                    : 0,
            ];
        });
    }

    /**
     * Get real-time (short-cached) admin dashboard overview metrics without any hardcoded fallback data.
     *
     * @return array<string, mixed>
     */
    public static function adminOverview(): array
    {
        return Cache::remember('dashboard:admin_overview', 60, function (): array {
            $dbTodayCollections = (float) PaymentTransaction::whereDate('created_at', today())
                ->where('status', 'successful')
                ->sum('amount');
            $dbTodayPayments = PaymentTransaction::whereDate('created_at', today())
                ->where('status', 'successful')
                ->count();

            if ($dbTodayPayments === 0) {
                $dbTodayCollections = (float) Enrollment::whereDate('updated_at', today())
                    ->where('fee_status', 'paid')
                    ->sum('fee_amount');
                $dbTodayPayments = Enrollment::whereDate('updated_at', today())
                    ->where('fee_status', 'paid')
                    ->count();
            }

            $dbPendingInstallments = StudentFeeInvoice::whereIn('status', ['pending', 'partial', 'overdue'])->count();
            if ($dbPendingInstallments === 0) {
                $dbPendingInstallments = Enrollment::whereIn('fee_status', ['pending', 'partial'])->count();
            }

            $totalPaidRevenue = (float) PaymentTransaction::where('status', 'successful')->sum('amount');
            if ($totalPaidRevenue === 0.0) {
                $totalPaidRevenue = (float) Enrollment::where('fee_status', 'paid')->sum('fee_amount');
            }

            $dbAvgCollection = $dbTodayPayments > 0 ? (int) round($dbTodayCollections / $dbTodayPayments) : 0;
            $totalActiveEnrollments = Enrollment::where('status', 'active')->count();
            $activeBatchesCount = Batch::where('status', 'active')->count();
            $totalCoursesCount = Course::where('status', 'active')->count();
            $pendingProfileRequestsCount = ProfileUpdateRequest::where('status', 'pending')->count();
            $sectionsCapacity = (int) Section::where('status', 'active')->sum('capacity');
            $batchesCapacity = (int) Batch::where('status', 'active')->sum('max_students');

            $dbCourses = Course::with(['batches'])
                ->withCount(['enrollments' => fn ($q) => $q->where('status', 'active')])
                ->withSum(['enrollments as paid_revenue' => fn ($q) => $q->where('fee_status', 'paid')], 'fee_amount')
                ->orderByDesc('enrollments_count')
                ->take(6)
                ->get();

            $topCourses = $dbCourses->map(function (Course $course, int $idx): array {
                $isFree = $course->isFree() || $course->fee_type === 'free';

                return [
                    'rank' => $idx + 1,
                    'name' => $course->name,
                    'code' => $course->code,
                    'category' => $course->category,
                    'is_free' => $isFree,
                    'enrolled' => (int) $course->enrollments_count,
                    'batch' => $course->batches->first()?->name ?? __('All Batches'),
                    'revenue' => (float) ($course->paid_revenue ?? 0),
                ];
            })->all();

            $dbBatches = Batch::withCount(['enrollments' => fn ($q) => $q->where('status', 'active')])
                ->where('status', 'active')
                ->take(4)
                ->get();

            $lowFillBatches = $dbBatches->map(function (Batch $batch): array {
                $capacity = (int) ($batch->max_students ?: 0);
                $occupied = (int) $batch->enrollments_count;
                $seatsLeft = $capacity > 0 ? max(0, $capacity - $occupied) : 0;

                return [
                    'name' => "{$batch->name} ({$batch->academic_year})",
                    'seats' => $seatsLeft,
                    'capacity' => $capacity,
                ];
            })->all();

            $chartVars = [
                'var(--chart-1)',
                'var(--chart-2)',
                'var(--chart-3)',
                'var(--chart-4)',
                'var(--chart-5)',
            ];

            $courseMix = $dbCourses->map(function (Course $course, int $idx) use ($chartVars): array {
                return [
                    'name' => $course->name,
                    'value' => (int) $course->enrollments_count,
                    'color' => $chartVars[$idx % count($chartVars)],
                ];
            })->filter(fn (array $slice): bool => $slice['value'] > 0)->values()->all();

            // Real 14-day enrollment activity vs prior 14 days
            $startCurrent = today()->subDays(13);
            $startPrevious = today()->subDays(27);

            $dailyEnrollments = Enrollment::query()
                ->where('created_at', '>=', $startPrevious)
                ->select(DB::raw('DATE(created_at) as day'), DB::raw('COUNT(*) as total'))
                ->groupBy('day')
                ->pluck('total', 'day')
                ->all();

            $performanceData = [];
            for ($i = 0; $i < 14; $i++) {
                $curDate = $startCurrent->copy()->addDays($i);
                $prevDate = $startPrevious->copy()->addDays($i);
                $performanceData[] = [
                    'label' => $curDate->format('M d'),
                    'current' => (int) ($dailyEnrollments[$curDate->toDateString()] ?? 0),
                    'previous' => (int) ($dailyEnrollments[$prevDate->toDateString()] ?? 0),
                ];
            }

            $recentLogs = AuditLog::with('user')->latest()->take(6)->get();
            $activities = $recentLogs->map(function (AuditLog $log): array {
                return [
                    'user' => $log->user?->name ?? __('System'),
                    'action' => str_replace('_', ' ', (string) $log->event),
                    'amount' => $log->description ?: '',
                    'time' => $log->created_at?->diffForHumans() ?? '',
                ];
            })->all();

            $activeStaff = User::whereHas('roles', fn ($q) => $q->whereIn('name', [
                'Super Administrator',
                'Administrator',
                'Admissions Officer',
                'Faculty',
                'Accountant',
                'Staff',
            ]))
                ->with('roles')
                ->take(4)
                ->get();

            $recentLogins = $activeStaff->map(function (User $staff): array {
                $initials = strtoupper(
                    substr((string) ($staff->first_name ?: $staff->name), 0, 1)
                    .substr((string) ($staff->last_name ?: ''), 0, 1)
                );

                return [
                    'initials' => $initials ?: 'U',
                    'name' => $staff->name,
                    'status' => $staff->isOnline() ? 'Online' : 'Offline',
                    'detail' => $staff->roles->first()?->name ?? __('Staff Member'),
                    'ip' => 'Internal LAN',
                ];
            })->all();

            // Real 7-day activity heatmap from AuditLog
            $dayNames = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
            $heatmapCounts = [];
            foreach ($dayNames as $d) {
                $heatmapCounts[$d] = array_fill(0, 24, 0);
            }

            $maxCell = 0;
            $recentAuditTimestamps = AuditLog::query()
                ->where('created_at', '>=', Carbon::now()->subDays(7))
                ->pluck('created_at');

            foreach ($recentAuditTimestamps as $ts) {
                if (! $ts instanceof Carbon) {
                    continue;
                }
                $dayKey = $ts->format('D');
                $hourKey = (int) $ts->format('G');
                if (isset($heatmapCounts[$dayKey][$hourKey])) {
                    $heatmapCounts[$dayKey][$hourKey]++;
                    $maxCell = max($maxCell, $heatmapCounts[$dayKey][$hourKey]);
                }
            }

            $heatmapData = [];
            foreach ($dayNames as $d) {
                $heatmapData[$d] = [];
                foreach (range(0, 23) as $h) {
                    $heatmapData[$d][$h] = $maxCell > 0 ? round($heatmapCounts[$d][$h] / $maxCell, 2) : 0;
                }
            }

            return compact(
                'dbTodayCollections',
                'dbTodayPayments',
                'dbPendingInstallments',
                'totalPaidRevenue',
                'dbAvgCollection',
                'totalActiveEnrollments',
                'activeBatchesCount',
                'totalCoursesCount',
                'pendingProfileRequestsCount',
                'sectionsCapacity',
                'batchesCapacity',
                'topCourses',
                'lowFillBatches',
                'courseMix',
                'performanceData',
                'activities',
                'recentLogins',
                'heatmapData'
            );
        });
    }
}
