<?php

namespace Database\Seeders;

use App\Models\Batch;
use App\Models\PartnerInstitute;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PartnerInstituteSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DB::transaction(function (): void {
            $institutes = [
                [
                    'code' => 'SIA',
                    'name' => 'Shankar IAS Academy (SIA)',
                    'description' => 'Academic partner institute for UPSC Civil Services coaching (2021 to 2024 batches).',
                    'start_date' => '2021-01-01',
                    'end_date' => '2024-12-31',
                    'status' => PartnerInstitute::STATUS_MOU_EXPIRED,
                    'batch_codes' => ['BATCH-2021', 'BATCH-2022', 'BATCH-2023', 'BATCH-2024'],
                ],
                [
                    'code' => 'KSG',
                    'name' => 'Khan Study Group (KSG)',
                    'description' => 'Academic partner institute for UPSC Civil Services coaching (2021 to 2024 batches).',
                    'start_date' => '2021-01-01',
                    'end_date' => '2024-12-31',
                    'status' => PartnerInstitute::STATUS_MOU_EXPIRED,
                    'batch_codes' => ['BATCH-2021', 'BATCH-2022', 'BATCH-2023', 'BATCH-2024'],
                ],
                [
                    'code' => 'DHYEYA',
                    'name' => 'Dhyeya IAS',
                    'description' => 'Academic partner institute for UPSC Civil Services coaching (2025 – 2026 batches).',
                    'start_date' => '2025-01-01',
                    'end_date' => '2026-12-31',
                    'status' => PartnerInstitute::STATUS_ACTIVE,
                    'batch_codes' => ['BATCH-2025', 'BATCH-2026'],
                ],
                [
                    'code' => 'SHUBHRA',
                    'name' => 'Shubhra Ranjan IAS Study Pvt. Ltd',
                    'description' => 'Academic partner institute for UPSC Civil Services coaching (2025, 2027 batches).',
                    'start_date' => '2025-01-01',
                    'end_date' => '2027-12-31',
                    'status' => PartnerInstitute::STATUS_ACTIVE,
                    'batch_codes' => ['BATCH-2025', 'BATCH-2027'],
                ],
            ];

            foreach ($institutes as $item) {
                $batchCodes = $item['batch_codes'];
                unset($item['batch_codes']);

                $institute = PartnerInstitute::updateOrCreate(
                    ['code' => $item['code']],
                    $item
                );

                $batchIds = Batch::whereIn('code', $batchCodes)->pluck('id')->all();
                if (! empty($batchIds)) {
                    $institute->batches()->sync($batchIds);
                }
            }
        });
    }
}
