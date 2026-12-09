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
            // SuperAdminSeeder::class,
            TeamSntcsscSeeder::class,
            AcademicSeeder::class,
            Batch2022ImportSeeder::class,
            Batch2023ImportSeeder::class,
            Batch2024ImportSeeder::class,
            Batch2025ImportSeeder::class,
            Batch2026ImportSeeder::class,
            Batch2027ImportSeeder::class,
            Batch2027TuitionFeesSeeder::class,
            Batch2027AttendanceSeeder::class,
            Legacy2024PortalEnrichmentSeeder::class,
            Legacy2024CcApplicantsEnrichmentSeeder::class,
            Legacy2025AdmitEnrichmentSeeder::class,
            LegacyMgp2025EnrichmentSeeder::class,
            Legacy2026OtrEnrichmentSeeder::class,
            ClassroomSeeder::class,
            FacultySeeder::class,
            PartnerInstituteSeeder::class,
            OptionalSubjectSeeder::class,
            MockInterviewDataSeeder::class,
            HostelSeeder::class,
            LeaveAndAttendanceSeeder::class,
            ExaminationSeeder::class,
            // StudentTestSeeder::class,
            LibrarySeeder::class,
            AcademicCalendarSeeder::class,
            DocumentSeeder::class,
            StudyMaterialSeeder::class,
            TicketSystemSeeder::class,
        ]);
    }
}
