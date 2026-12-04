<?php

namespace Database\Seeders;

use App\Models\Batch;
use App\Models\BatchCourse;
use App\Models\Course;
use App\Models\Section;
use App\Models\Setting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AcademicSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DB::transaction(function () {
            // 1. Seed Student ID Generation Config in Settings
            Setting::updateOrCreate(
                ['key' => 'student_id_config'],
                [
                    'value' => json_encode([
                        'sequence_length' => 4,
                        'default_fallback_identifier' => '0',
                        'course_identifiers' => [
                            'CC' => '1',
                            'PCC' => '3',
                            'MGP' => '4',
                            'IGP' => '5',
                            'SFG' => '6',
                        ],
                        'section_identifiers' => [
                            'Section A' => '1',
                            'Section B' => '2',
                            'Section C' => '3',
                        ],
                    ]),
                    'group' => 'academic',
                    'type' => Setting::TYPE_JSON,
                    'label' => 'Student ID Generation Config',
                    'status' => true,
                ]
            );

            // 2. Seed Batches (2021 - 2027)
            $batchesMeta = [
                'BATCH-2021' => [
                    'name' => '2021 Batch',
                    'academic_year' => '2021',
                    'start_date' => '2021-07-10',
                    'end_date' => '2022-06-10',
                    'status' => 'completed',
                    'description' => 'Academic session for UPSC Civil Services Examination 2021.',
                    'max_students' => 150,
                ],
                'BATCH-2022' => [
                    'name' => '2022 Batch',
                    'academic_year' => '2022',
                    'start_date' => '2021-11-27',
                    'end_date' => '2022-05-12',
                    'status' => 'completed',
                    'description' => 'Academic session for UPSC Civil Services Examination 2022.',
                    'max_students' => 160,
                ],
                'BATCH-2023' => [
                    'name' => '2023 Batch',
                    'academic_year' => '2023',
                    'start_date' => '2022-07-05',
                    'end_date' => '2024-02-24',
                    'status' => 'completed',
                    'description' => 'Academic session for UPSC Civil Services Examination 2023.',
                    'max_students' => 170,
                ],
                'BATCH-2024' => [
                    'name' => '2024 Batch',
                    'academic_year' => '2024',
                    'start_date' => '2023-07-22',
                    'end_date' => '2025-03-01',
                    'status' => 'completed',
                    'description' => 'Academic session for UPSC Civil Services Examination 2024.',
                    'max_students' => 180,
                ],
                'BATCH-2025' => [
                    'name' => '2025 Batch',
                    'academic_year' => '2025',
                    'start_date' => '2024-07-29',
                    'end_date' => '2026-02-12',
                    'status' => 'completed',
                    'description' => 'Academic session for UPSC Civil Services Examination 2025.',
                    'max_students' => 180,
                ],
                'BATCH-2026' => [
                    'name' => '2026 Batch',
                    'academic_year' => '2026',
                    'start_date' => '2025-07-11',
                    'end_date' => '2027-02-28',
                    'status' => 'active',
                    'description' => 'Academic session for UPSC Civil Services Examination 2026.',
                    'max_students' => 200,
                ],
                'BATCH-2027' => [
                    'name' => '2027 Batch',
                    'academic_year' => '2027',
                    'start_date' => '2026-08-03',
                    'end_date' => '2027-10-31',
                    'status' => 'upcoming',
                    'description' => 'Academic session for UPSC Civil Services Examination 2027.',
                    'max_students' => 250,
                ],
            ];

            $seededBatches = [];
            foreach ($batchesMeta as $code => $meta) {
                $seededBatches[$code] = Batch::updateOrCreate(['code' => $code], $meta);
            }

            $batch2026 = $seededBatches['BATCH-2026'];
            $batch2027 = $seededBatches['BATCH-2027'];

            // 3. Seed Courses (CC, MGP, IGP, PCC, SFG)
            $coursesData = [
                [
                    'name' => 'Composite Course (CC)',
                    'code' => 'CC',
                    'category' => 'Classroom',
                    'description' => 'Flagship 10-month classroom coaching programme covering UPSC CSE Prelims, Mains, and general mentorship with optional subject guidance.',
                    'duration' => '10 Months',
                    'fee' => 1000.00, // Monthly tuition fee for Unreserved (UR) category
                    'fee_type' => 'monthly',
                    'fee_reserved' => 500.00, // Monthly tuition fee for SC, ST, OBC, EWS categories
                    'capacity' => 200,
                    'has_sections' => true,
                    'identifier_code' => '1',
                    'admit_once_only' => true,
                    'status' => 'active',
                ],
                [
                    'name' => 'Mains Guidance Programme (MGP)',
                    'code' => 'MGP',
                    'category' => 'Guidance',
                    'description' => 'Systematic answer writing evaluation, GS Papers 1 to 4 coverage, and essay writing mentorship for UPSC Mains (Free of cost).',
                    'duration' => '16 Weeks',
                    'fee' => 0.00,
                    'fee_type' => 'free',
                    'fee_reserved' => 0.00,
                    'capacity' => null,
                    'has_sections' => false,
                    'identifier_code' => '4',
                    'admit_once_only' => false,
                    'status' => 'active',
                ],
                [
                    'name' => 'Interview Guidance Programme (IGP)',
                    'code' => 'IGP',
                    'category' => 'Interview',
                    'description' => 'Comprehensive personality test grooming, DAF in-depth scrutiny, and mock interview panels with retired diplomats and civil servants (Free of cost).',
                    'duration' => '4 Weeks',
                    'fee' => 0.00,
                    'fee_type' => 'free',
                    'fee_reserved' => 0.00,
                    'capacity' => null,
                    'has_sections' => false,
                    'identifier_code' => '5',
                    'admit_once_only' => false,
                    'status' => 'active',
                ],
                [
                    'name' => 'Prelims Crash Course (PCC)',
                    'code' => 'PCC',
                    'category' => 'Crash Course',
                    'description' => 'Intensive 3-month high-yield revision and test series module dedicated to UPSC Prelims General Studies (Paper 1) and CSAT (Paper 2).',
                    'duration' => '3 Months',
                    'fee' => 1500.00, // Unreserved category fee
                    'fee_type' => 'one_time',
                    'fee_reserved' => 750.00, // Reserved category (SC, ST, OBC, EWS) fee
                    'capacity' => null,
                    'has_sections' => false,
                    'identifier_code' => '3',
                    'admit_once_only' => false,
                    'status' => 'active',
                ],
                [
                    'name' => 'Special Focus Group (SFG)',
                    'code' => 'SFG',
                    'category' => 'Guidance',
                    'description' => 'Targeted intensive mentorship and daily practice programme for focused civil services aspirants (Free of cost).',
                    'duration' => '12 Weeks',
                    'fee' => 0.00,
                    'fee_type' => 'free',
                    'fee_reserved' => 0.00,
                    'capacity' => null,
                    'has_sections' => false,
                    'identifier_code' => '6',
                    'admit_once_only' => false,
                    'status' => 'active',
                ],
            ];

            $seededCourses = [];
            foreach ($coursesData as $courseItem) {
                $seededCourses[$courseItem['code']] = Course::updateOrCreate(
                    ['code' => $courseItem['code']],
                    $courseItem
                );
            }

            // Remove legacy seeder courses that have no student enrollments
            Course::whereNotIn('code', array_keys($seededCourses))
                ->whereDoesntHave('enrollments')
                ->delete();

            // 4. Attach Courses with Batch-Specific Inauguration, Start & End Dates (2021 - 2027)
            $batchCourseSchedules = [
                'BATCH-2021' => [
                    'PCC' => [
                        'inauguration_date' => '2021-07-10',
                        'inauguration_type' => 'session',
                        'mode' => 'online',
                        'start_date' => '2021-07-10',
                        'end_date' => null,
                        'is_end_date_expected' => false,
                        'schedule_label' => 'Online Prelims Crash Course held on 10/07/2021',
                        'status' => 'completed',
                        'remarks' => 'Online Prelims Crash Course held on 10/07/2021.',
                    ],
                    'IGP' => [
                        'inauguration_date' => null,
                        'inauguration_type' => 'session',
                        'mode' => 'offline',
                        'start_date' => '2022-03-26',
                        'end_date' => '2022-06-10',
                        'is_end_date_expected' => false,
                        'schedule_label' => 'Mock interview: 26/03/2022 to 10/06/2022',
                        'status' => 'completed',
                        'remarks' => 'Interview Guidance / Mock Interview conducted from 26/03/2022 to 10/06/2022.',
                    ],
                ],
                'BATCH-2022' => [
                    'CC' => [
                        'inauguration_date' => '2021-11-27',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2021-11-28',
                        'end_date' => '2022-04-30',
                        'is_end_date_expected' => false,
                        'schedule_label' => 'Ends April 2022',
                        'status' => 'completed',
                        'remarks' => 'Inauguration on 27.11.2021; classes started 28.11.2021 and ended April 2022.',
                    ],
                    'PCC' => [
                        'inauguration_date' => null,
                        'inauguration_type' => 'session',
                        'mode' => 'offline',
                        'start_date' => '2022-02-26',
                        'end_date' => '2022-05-12',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Started 26/02/2022 and continued till 12.05.2022.',
                    ],
                    'MGP' => [
                        'status' => 'completed',
                        'schedule_label' => 'Archive record',
                        'remarks' => 'Mains Guidance Programme (MGP) — 2022 Batch.',
                    ],
                    'IGP' => [
                        'status' => 'completed',
                        'schedule_label' => 'Archive record',
                        'remarks' => 'Interview Guidance Programme (IGP) — 2022 Batch.',
                    ],
                ],
                'BATCH-2023' => [
                    'CC' => [
                        'inauguration_date' => '2022-07-05',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2022-07-06',
                        'end_date' => '2023-04-30',
                        'is_end_date_expected' => false,
                        'schedule_label' => 'Ends April 2023',
                        'status' => 'completed',
                        'remarks' => 'Inauguration on 05.07.2022; classes started 06.07.2022 and ended April 2023.',
                    ],
                    'PCC' => [
                        'inauguration_date' => '2022-11-25',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2022-11-25',
                        'end_date' => '2023-02-25',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Inaugural session and classes started on 25.11.2022; ended 25.02.2023.',
                    ],
                    'MGP' => [
                        'inauguration_date' => '2023-07-01',
                        'inauguration_type' => 'orientation',
                        'mode' => 'offline',
                        'start_date' => '2023-07-01',
                        'end_date' => '2023-09-30',
                        'is_end_date_expected' => false,
                        'schedule_label' => 'Continues till September 2023',
                        'status' => 'completed',
                        'remarks' => 'Orientation session on 01.07.2023; classes continued till September 2023.',
                    ],
                    'IGP' => [
                        'inauguration_date' => '2023-10-07',
                        'inauguration_type' => 'orientation',
                        'mode' => 'offline',
                        'start_date' => '2023-11-16',
                        'end_date' => '2024-02-24',
                        'is_end_date_expected' => false,
                        'milestones' => [
                            ['title' => 'Orientation Session', 'date' => '2023-10-07'],
                            ['title' => 'Mock Interview Board Started', 'date' => '2023-11-16'],
                        ],
                        'status' => 'completed',
                        'remarks' => 'Orientation on 07.10.2023; mock interview board ran 16.11.2023 to 24.02.2024.',
                    ],
                ],
                'BATCH-2024' => [
                    'CC' => [
                        'inauguration_date' => '2023-07-22',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2023-07-23',
                        'end_date' => '2024-04-30',
                        'is_end_date_expected' => false,
                        'schedule_label' => 'Ends April 2024',
                        'status' => 'completed',
                        'remarks' => 'Inauguration on 22.07.2023; classes started 23.07.2023 and ended April 2024.',
                    ],
                    'PCC' => [
                        'inauguration_date' => null,
                        'inauguration_type' => 'session',
                        'mode' => 'offline',
                        'start_date' => '2023-12-07',
                        'end_date' => '2024-06-05',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Started 07.12.2023 and continued till 05.06.2024.',
                    ],
                    'MGP' => [
                        'inauguration_date' => null,
                        'inauguration_type' => 'session',
                        'mode' => 'offline',
                        'start_date' => '2024-07-08',
                        'end_date' => '2024-12-21',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Started 08.07.2024 and ended 21.12.2024.',
                    ],
                    'IGP' => [
                        'inauguration_date' => null,
                        'inauguration_type' => 'session',
                        'mode' => 'offline',
                        'start_date' => '2024-10-02',
                        'end_date' => '2025-03-01',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Interview Guidance Programme (IGP) ran 02.10.2024 to 01.03.2025.',
                    ],
                ],
                'BATCH-2025' => [
                    'CC' => [
                        'inauguration_date' => '2024-07-29',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2024-08-02',
                        'end_date' => '2025-05-07',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Inauguration on 29.07.2024; classes started 02.08.2024 and ended 07.05.2025.',
                    ],
                    'PCC' => [
                        'inauguration_date' => '2024-12-09',
                        'inauguration_type' => 'orientation',
                        'mode' => 'online',
                        'start_date' => '2024-12-09',
                        'end_date' => '2025-03-07',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Orientation/inauguration on 09.12.2024; online classes started same day and ended 07.03.2025.',
                    ],
                    'MGP' => [
                        'inauguration_date' => '2025-06-20',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2025-06-20',
                        'end_date' => '2025-08-18',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Inaugural session on 20.06.2025; ended 18.08.2025.',
                    ],
                    'IGP' => [
                        'inauguration_date' => null,
                        'inauguration_type' => 'session',
                        'mode' => 'offline',
                        'start_date' => '2025-11-17',
                        'end_date' => '2026-02-12',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Interview Guidance Programme (IGP) started 17.11.2025 and ended 12.02.2026.',
                    ],
                ],
                'BATCH-2026' => [
                    'CC' => [
                        'inauguration_date' => '2025-07-11',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2025-07-12',
                        'end_date' => '2026-04-25',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Inauguration on 11.07.2025; classes started 12.07.2025 and ended 25.04.2026.',
                    ],
                    'PCC' => [
                        'inauguration_date' => '2025-12-12',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2025-12-12',
                        'end_date' => '2026-05-17',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Inaugurated/oriented and classes started 12.12.2025; ended 17.05.2026.',
                    ],
                    'MGP' => [
                        'inauguration_date' => '2026-06-23',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2026-06-23',
                        'end_date' => '2026-08-15',
                        'is_end_date_expected' => false,
                        'status' => 'completed',
                        'remarks' => 'Inaugurated and classes started 23.06.2026; ended 15.08.2026.',
                    ],
                    'IGP' => [
                        'inauguration_date' => '2026-11-20',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2026-11-20',
                        'end_date' => '2027-02-28',
                        'is_end_date_expected' => true,
                        'schedule_label' => 'Expected to end February 2027',
                        'milestones' => [
                            ['title' => '1st Mock Interview', 'date' => '2026-12-12'],
                            ['title' => '2nd Mock Interview', 'date' => '2026-12-19'],
                        ],
                        'status' => 'active',
                        'remarks' => 'Interview Guidance Programme (IGP) inaugurated & started 20.11.2026; 1st & 2nd Mock Interviews on 12 & 19 Dec 2026.',
                    ],
                ],
                'BATCH-2027' => [
                    'CC' => [
                        'inauguration_date' => '2026-08-03',
                        'inauguration_type' => 'inauguration',
                        'mode' => 'offline',
                        'start_date' => '2026-08-04',
                        'end_date' => '2027-04-30',
                        'is_end_date_expected' => true,
                        'schedule_label' => 'Expected April 2027',
                        'status' => 'active',
                        'remarks' => 'Inauguration on 03.08.2026; classes started 04.08.2026; expected to end April 2027.',
                    ],
                    'PCC' => [
                        'inauguration_date' => null,
                        'inauguration_type' => 'orientation',
                        'mode' => 'offline',
                        'start_date' => null,
                        'end_date' => null,
                        'is_end_date_expected' => true,
                        'schedule_label' => 'Inauguration / Orientation expected December 2026',
                        'status' => 'upcoming',
                        'remarks' => 'Inauguration or orientation programme expected in December 2026.',
                    ],
                    'MGP' => [
                        'inauguration_date' => null,
                        'inauguration_type' => 'orientation',
                        'mode' => 'offline',
                        'start_date' => null,
                        'end_date' => null,
                        'is_end_date_expected' => true,
                        'schedule_label' => 'Expected June 2027',
                        'status' => 'upcoming',
                        'remarks' => 'Mains Guidance Programme (MGP) expected June 2027.',
                    ],
                    'IGP' => [
                        'inauguration_date' => null,
                        'inauguration_type' => 'orientation',
                        'mode' => 'offline',
                        'start_date' => null,
                        'end_date' => null,
                        'is_end_date_expected' => true,
                        'schedule_label' => 'Expected October 2027',
                        'status' => 'upcoming',
                        'remarks' => 'Interview Guidance Programme (IGP) expected October 2027.',
                    ],
                ],
            ];

            foreach ($batchCourseSchedules as $batchCode => $courseSchedules) {
                $batch = $seededBatches[$batchCode];
                foreach ($courseSchedules as $courseCode => $schedule) {
                    $course = $seededCourses[$courseCode] ?? null;
                    if (! $course) {
                        continue;
                    }

                    BatchCourse::updateOrCreate(
                        ['batch_id' => $batch->id, 'course_id' => $course->id],
                        array_merge([
                            'capacity' => $courseCode === 'CC' ? 200 : $course->capacity,
                            'fee' => $course->fee,
                            'inauguration_date' => null,
                            'inauguration_type' => 'inauguration',
                            'mode' => 'offline',
                            'start_date' => null,
                            'end_date' => null,
                            'is_end_date_expected' => false,
                            'schedule_label' => null,
                            'milestones' => null,
                            'status' => 'active',
                            'remarks' => null,
                        ], $schedule)
                    );
                }
            }

            // Also ensure SFG is available for 2026 & 2027 batches
            if (isset($seededCourses['SFG'])) {
                $sfgCourse = $seededCourses['SFG'];
                foreach ([$batch2026, $batch2027] as $targetBatch) {
                    BatchCourse::firstOrCreate(
                        ['batch_id' => $targetBatch->id, 'course_id' => $sfgCourse->id],
                        [
                            'capacity' => $sfgCourse->capacity,
                            'fee' => $sfgCourse->fee,
                            'status' => $targetBatch->code === 'BATCH-2026' ? 'active' : 'upcoming',
                        ]
                    );
                }
            }

            // 5. Seed Sections (A & B) — only applicable for Composite Course (CC)
            $ccCourse = $seededCourses['CC'];
            foreach ([$batch2026, $batch2027] as $ccBatch) {
                Section::updateOrCreate(
                    [
                        'batch_id' => $ccBatch->id,
                        'course_id' => $ccCourse->id,
                        'code' => '1',
                    ],
                    [
                        'name' => 'Section A',
                        'capacity' => 100,
                        'room_number' => 'Common Study Room (Ganga Hostel)',
                        'timing' => 'Mon–Fri · 08:00–11:00',
                        'status' => 'active',
                    ]
                );

                Section::updateOrCreate(
                    [
                        'batch_id' => $ccBatch->id,
                        'course_id' => $ccCourse->id,
                        'code' => '2',
                    ],
                    [
                        'name' => 'Section B',
                        'capacity' => 100,
                        'room_number' => 'Seminar Hall 3 (Annexe Building)',
                        'timing' => 'Mon–Fri · 16:00–19:00',
                        'status' => 'active',
                    ]
                );
            }
        });
    }
}
