<?php

namespace Database\Seeders;

use App\Models\InterviewBoardMember;
use App\Models\MockInterviewCandidate;
use App\Models\MockInterviewSession;
use App\Models\MockInterviewSessionMember;
use App\Models\User;
use App\Services\RbacService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MockInterviewDataSeeder extends Seeder
{
    /**
     * Run the database seeds to import consolidated Mock Interview sessions, panelists, candidates, and recordings from private storage.
     */
    public function run(): void
    {
        $filePath = storage_path('app/private/imports/mock_interview/mock_interview_consolidated.json');

        if (! file_exists($filePath)) {
            throw new RuntimeException("Consolidated mock interview import file not found at: {$filePath}");
        }

        $payload = json_decode((string) file_get_contents($filePath), true);

        if (! is_array($payload) || empty($payload['sessions'])) {
            throw new RuntimeException('Consolidated mock interview JSON payload is invalid or empty.');
        }

        RbacService::seedDefaults();

        $defaultPassword = Hash::make('Password@1234');
        $adminUserId = User::role('Super Administrator')->value('id');

        try {
            DB::transaction(function () use ($payload, $defaultPassword, $adminUserId): void {
                // 1. Seed / Upsert Interview Board Members Pool
                $panelistMap = [];

                foreach ($payload['panelists'] ?? [] as $panelistData) {
                    $email = $panelistData['email'] ?? null;
                    $phone = $panelistData['phone'] ?? null;
                    $name = $panelistData['name'];

                    $linkedUserId = $this->findMatchingUser($email, $phone)?->id;

                    $member = InterviewBoardMember::withTrashed()
                        ->when($email, fn ($q) => $q->where('email', $email))
                        ->when(! $email, fn ($q) => $q->where('name', $name))
                        ->first();

                    if (! $member && $email) {
                        $member = InterviewBoardMember::withTrashed()->where('name', $name)->first();
                    }

                    $attributes = [
                        'user_id' => $linkedUserId,
                        'name' => $name,
                        'email' => $email,
                        'phone' => $phone,
                        'designation' => $panelistData['designation'] ?? null,
                        'specialization' => $panelistData['specialization'] ?? null,
                        'status' => InterviewBoardMember::STATUS_ACTIVE,
                        'updated_by' => $adminUserId,
                    ];

                    if ($member) {
                        if ($member->trashed()) {
                            $member->restore();
                        }

                        $member->update($attributes);
                    } else {
                        $member = InterviewBoardMember::create([
                            ...$attributes,
                            'member_code' => InterviewBoardMember::generateNextMemberCode(),
                            'created_by' => $adminUserId,
                        ]);
                    }

                    $panelistMap[$panelistData['key']] = $member;
                }

                // 2. Seed / Upsert Sessions, Board Composition, and Candidate Appearances
                foreach ($payload['sessions'] as $sessionData) {
                    $session = MockInterviewSession::withTrashed()
                        ->where('session_code', $sessionData['session_code'])
                        ->first();

                    $sessionAttributes = [
                        'title' => $sessionData['title'],
                        'session_number' => $sessionData['session_number'],
                        'academic_year' => $sessionData['academic_year'],
                        'session_date' => $sessionData['session_date'],
                        'start_time' => $sessionData['start_time'],
                        'end_time' => $sessionData['end_time'],
                        'reporting_time' => $sessionData['reporting_time'],
                        'venue_address' => $sessionData['venue_address'],
                        'default_interview_duration' => 30,
                        'default_buffer_duration' => 5,
                        'status' => $sessionData['status'] ?? MockInterviewSession::STATUS_COMPLETED,
                        'updated_by' => $adminUserId,
                    ];

                    if ($session) {
                        if ($session->trashed()) {
                            $session->restore();
                        }

                        $session->update($sessionAttributes);
                    } else {
                        $session = MockInterviewSession::create([
                            ...$sessionAttributes,
                            'session_code' => $sessionData['session_code'],
                            'created_by' => $adminUserId,
                        ]);
                    }

                    // Assign board members (chairperson first)
                    $members = $sessionData['members'] ?? [];
                    usort($members, fn ($a, $b) => ($a['role'] === 'chairperson' ? 0 : 1) <=> ($b['role'] === 'chairperson' ? 0 : 1));

                    foreach ($members as $idx => $memberEntry) {
                        $boardMember = $panelistMap[$memberEntry['panelist_key']] ?? null;
                        if (! $boardMember) {
                            continue;
                        }

                        $sessionMember = MockInterviewSessionMember::withTrashed()
                            ->where('mock_interview_session_id', $session->id)
                            ->where('interview_board_member_id', $boardMember->id)
                            ->first();

                        $memberAttrs = [
                            'role' => $memberEntry['role'],
                            'order_index' => $idx + 1,
                            'attendance_status' => 'attended',
                            'remarks' => $memberEntry['label'] ?? null,
                        ];

                        if ($sessionMember) {
                            if ($sessionMember->trashed()) {
                                $sessionMember->restore();
                            }

                            $sessionMember->update($memberAttrs);
                        } else {
                            MockInterviewSessionMember::create([
                                ...$memberAttrs,
                                'mock_interview_session_id' => $session->id,
                                'interview_board_member_id' => $boardMember->id,
                            ]);
                        }
                    }

                    // Assign candidates with sequential 30-min slots
                    $slotStart = Carbon::parse($sessionData['start_time']);

                    foreach ($sessionData['candidates'] ?? [] as $idx => $candData) {
                        $user = $this->findOrCreateCandidateUser($candData, $defaultPassword);
                        $slotEnd = (clone $slotStart)->addMinutes(30);

                        $candidate = MockInterviewCandidate::withTrashed()
                            ->where('mock_interview_session_id', $session->id)
                            ->where('user_id', $user->id)
                            ->first();

                        $hasRecording = ! empty($candData['recording_url']);

                        $candAttrs = [
                            'sequence_number' => $idx + 1,
                            'scheduled_start_time' => $slotStart->format('H:i:s'),
                            'scheduled_end_time' => $slotEnd->format('H:i:s'),
                            'duration_minutes' => 30,
                            'attending_mode' => $candData['attending_mode'] ?? MockInterviewCandidate::MODE_OFFLINE,
                            'venue_address' => ($candData['attending_mode'] ?? 'offline') === 'offline' ? $session->venue_address : null,
                            'status' => $candData['status'] ?? MockInterviewCandidate::STATUS_COMPLETED,
                            'interview_score' => $candData['interview_score'] ?? null,
                            'board_feedback' => $candData['board_feedback'] ?? null,
                            'recording_type' => 'url',
                            'recording_url' => $candData['recording_url'] ?? null,
                            'recording_status' => $hasRecording ? MockInterviewCandidate::RECORDING_AVAILABLE : MockInterviewCandidate::RECORDING_NOT_AVAILABLE,
                            'recording_uploaded_at' => $hasRecording ? Carbon::parse($sessionData['session_date'])->endOfDay() : null,
                            'recording_notes' => $candData['notes'] ?? null,
                            'updated_by' => $adminUserId,
                        ];

                        if ($candidate) {
                            if ($candidate->trashed()) {
                                $candidate->restore();
                            }

                            $candidate->update($candAttrs);
                        } else {
                            MockInterviewCandidate::create([
                                ...$candAttrs,
                                'mock_interview_session_id' => $session->id,
                                'user_id' => $user->id,
                                'created_by' => $adminUserId,
                            ]);
                        }

                        $slotStart = (clone $slotEnd)->addMinutes(5);
                    }
                }
            });
        } catch (Throwable $e) {
            Log::error('MockInterviewDataSeeder failed', ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    protected function findMatchingUser(?string $email, ?string $phone): ?User
    {
        if ($email) {
            $byEmail = User::withTrashed()->where('email', $email)->first();
            if ($byEmail) {
                return $byEmail;
            }
        }

        if ($phone) {
            $digits10 = substr(preg_replace('/\D+/', '', $phone), -10);
            $byPhone = User::withTrashed()
                ->where('phone', $phone)
                ->when(strlen($digits10) === 10, fn ($q) => $q->orWhere('phone', $digits10)->orWhere('phone', '+91'.$digits10))
                ->first();

            if ($byPhone) {
                return $byPhone;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $candData
     */
    protected function findOrCreateCandidateUser(array $candData, string $defaultPassword): User
    {
        $email = $candData['email'] ?? null;
        $phone = $candData['phone'] ?? null;
        $name = $candData['name'];

        $user = $this->findMatchingUser($email, $email ? null : $phone);

        if ($user) {
            if ($user->trashed()) {
                $user->restore();
            }

            return $user;
        }

        $fallbackEmail = $email ?: Str::slug($name, '.').'@mock-candidate.sntcssc.in';

        $user = User::withTrashed()->where('email', $fallbackEmail)->first();
        if ($user) {
            if ($user->trashed()) {
                $user->restore();
            }

            return $user;
        }

        // Avoid unique phone collision if two different candidates share a contact number in source data
        $safePhone = ($phone && ! $this->findMatchingUser(null, $phone)) ? $phone : null;

        $parts = explode(' ', trim($name), 2);
        $user = User::create([
            'name' => $name,
            'first_name' => $parts[0] ?? $name,
            'last_name' => $parts[1] ?? '',
            'email' => $fallbackEmail,
            'phone' => $safePhone,
            'whatsapp_no' => $safePhone,
            'status' => 'active',
            'password' => $defaultPassword,
            'email_verified_at' => now(),
            'phone_verified_at' => $safePhone ? now() : null,
        ]);

        if (! $user->hasRole('Student')) {
            $user->assignRole('Student');
        }

        return $user;
    }
}
