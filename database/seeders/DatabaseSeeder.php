<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        if (! User::where('email', 'test@example.com')->exists()) {
            User::factory()->create([
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);
        }

        $this->call([
            SettingsSeeder::class,
            SiteModeSeeder::class,
            LanguageSeeder::class,
            MessageTemplateSeeder::class,
            PageSeeder::class,
            ContactMasterSeeder::class,
            CronJobSeeder::class,
            FeeTypeSeeder::class,
            RbacSeeder::class,
            SuperAdminSeeder::class,
            AcademicSeeder::class,
            Batch2027ImportSeeder::class,
            Batch2027TuitionFeesSeeder::class,
            ClassroomSeeder::class,
            FacultySeeder::class,
            PartnerInstituteSeeder::class,
            OptionalSubjectSeeder::class,
            HostelSeeder::class,
            LeaveAndAttendanceSeeder::class,
            ExaminationSeeder::class,
            StudentTestSeeder::class,
            LibrarySeeder::class,
            AcademicCalendarSeeder::class,
            DocumentSeeder::class,
            StudyMaterialSeeder::class,
            TicketSystemSeeder::class,
        ]);
    }
}
