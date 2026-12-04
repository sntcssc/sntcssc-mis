<?php

namespace Database\Seeders;

use App\Models\Classroom;
use App\Models\Course;
use App\Models\Section;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ClassroomSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DB::transaction(function (): void {
            $ccCourse = Course::where('code', 'CC')->first();
            $sectionAIds = $ccCourse
                ? Section::where('course_id', $ccCourse->id)->where('name', 'Section A')->pluck('id')->all()
                : [];
            $sectionBIds = $ccCourse
                ? Section::where('course_id', $ccCourse->id)->where('name', 'Section B')->pluck('id')->all()
                : [];

            $classrooms = [
                [
                    'room_code' => 'CR-001',
                    'name' => 'Common Study Room, Ground Floor, Ganga Hostel, NSATI Campus',
                    'building' => 'Ganga Hostel, NSATI Campus',
                    'floor' => 'Ground Floor',
                    'capacity' => 100,
                    'room_type' => 'lecture_hall',
                    'status' => 'active',
                    'facilities' => ['projector', 'sound_system', 'air_conditioned', 'wifi'],
                    'assigned_courses' => $ccCourse ? [$ccCourse->id] : [],
                    'assigned_sections' => $sectionAIds,
                    'remarks' => 'Section A classroom for Composite Course (CC).',
                ],
                [
                    'room_code' => 'CR-002',
                    'name' => 'Seminar Hall 3, Second Floor, Annexe Building, NSATI Campus',
                    'building' => 'Annexe Building, NSATI Campus',
                    'floor' => 'Second Floor',
                    'capacity' => 100,
                    'room_type' => 'seminar_room',
                    'status' => 'active',
                    'facilities' => ['projector', 'sound_system', 'air_conditioned', 'wifi'],
                    'assigned_courses' => $ccCourse ? [$ccCourse->id] : [],
                    'assigned_sections' => $sectionBIds,
                    'remarks' => 'Section B classroom for Composite Course (CC).',
                ],
                [
                    'room_code' => 'CR-003',
                    'name' => 'Audio-Visual (AV) Room, First Floor, Annexe Building, NSATI Campus',
                    'building' => 'Annexe Building, NSATI Campus',
                    'floor' => 'First Floor',
                    'capacity' => 80,
                    'room_type' => 'smart_classroom',
                    'status' => 'active',
                    'facilities' => ['projector', 'smartboard', 'sound_system', 'video_conferencing', 'air_conditioned', 'wifi'],
                    'assigned_courses' => [],
                    'assigned_sections' => [],
                    'remarks' => 'Audio-Visual smart classroom for hybrid sessions and seminars.',
                ],
                [
                    'room_code' => 'CR-004',
                    'name' => 'Uttaran, First Floor, Annexe Building, NSATI Campus',
                    'building' => 'Annexe Building, NSATI Campus',
                    'floor' => 'First Floor',
                    'capacity' => 80,
                    'room_type' => 'lecture_hall',
                    'status' => 'active',
                    'facilities' => ['projector', 'sound_system', 'air_conditioned', 'wifi'],
                    'assigned_courses' => [],
                    'assigned_sections' => [],
                    'remarks' => 'Uttaran Lecture Hall at Annexe Building, NSATI Campus.',
                ],
                [
                    'room_code' => 'CR-005',
                    'name' => 'Rishi Arabindo Kakshya, Ground Floor, Annexe Building, NSATI Campus',
                    'building' => 'Annexe Building, NSATI Campus',
                    'floor' => 'Ground Floor',
                    'capacity' => 80,
                    'room_type' => 'lecture_hall',
                    'status' => 'active',
                    'facilities' => ['projector', 'sound_system', 'air_conditioned', 'wifi'],
                    'assigned_courses' => [],
                    'assigned_sections' => [],
                    'remarks' => 'Rishi Arabindo Kakshya at Ground Floor, Annexe Building, NSATI Campus.',
                ],
            ];

            foreach ($classrooms as $room) {
                Classroom::updateOrCreate(
                    ['room_code' => $room['room_code']],
                    $room
                );
            }
        });
    }
}
