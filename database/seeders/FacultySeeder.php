<?php

namespace Database\Seeders;

use App\Models\Faculty;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FacultySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $optionalPapers = [
            [
                'subject' => 'Anthropology',
                'faculty' => [
                    ['name' => 'Guha, Abhijit', 'qualification' => 'M.sc. (CU), PhD (VU)'],
                    ['name' => 'Guha, Sankha Priya', 'qualification' => 'M.Sc., (CU), Ph.D. (CU)'],
                    ['name' => 'Mondal, Gopal', 'qualification' => 'M.sc. (CU), PhD (CU)'],
                    ['name' => 'Das, Abhijit', 'qualification' => 'M.Sc. (CU), Ph.D. (CU)'],
                ],
            ],
            [
                'subject' => 'Bengali Literature',
                'faculty' => [
                    ['name' => 'Mondal, Sandip Kumar', 'qualification' => 'MA (CU), Ph.D. (CU)'],
                    ['name' => 'Sengupta, Sukalyani', 'qualification' => 'M.A. (Presidency University), M.Phil. (JU)'],
                ],
            ],
            [
                'subject' => 'Botany',
                'faculty' => [
                    ['name' => 'Majumdar, Shuvadeep', 'qualification' => 'M.Sc. (CU), Ph.D. (CU)'],
                ],
            ],
            [
                'subject' => 'Economics',
                'faculty' => [
                    ['name' => 'Chakraborty, Gorky', 'qualification' => 'M.Sc., Ph.D. (Dibrugarh University)'],
                    ['name' => 'Ghosh, Sahana', 'qualification' => 'M.A. (JNU), M.Phil. (DSE)'],
                    ['name' => 'Ghosh, Parimal', 'qualification' => 'M.Sc. (BU), Ph.D. (BU)'],
                ],
            ],
            [
                'subject' => 'English Literature',
                'faculty' => [
                    ['name' => 'Bhattacharya, Prodosh', 'qualification' => 'M.A. (Cal. et Oxon)'],
                ],
            ],
            [
                'subject' => 'Geography',
                'faculty' => [
                    ['name' => 'Patel, Priyank Pravin', 'qualification' => 'M.Sc. (CU), Ph.D. (CU)'],
                    ['name' => 'Sardar, Puja', 'qualification' => 'M.Sc. (CU), Ph.D. (CU)'],
                ],
            ],
            [
                'subject' => 'History',
                'faculty' => [
                    ['name' => 'Chakravarti, Ranabir', 'qualification' => 'MA (CU), Ph.D. (CU)'],
                    ['name' => 'Das, Supratim', 'qualification' => 'MA (CU), Ph.D. (CU)'],
                    ['name' => 'Ghosh, Suchandra', 'qualification' => 'MA (CU), Ph.D. (CU)'],
                    ['name' => 'Ghosh, Suparna', 'qualification' => 'M.A (JU) Ph.D. (JU)'],
                    ['name' => 'Pal Chaudhuri, Jyotirmoy', 'qualification' => 'M.A. (C.U.), Ph.D. (University of Birmingham)'],
                    ['name' => 'Ray, Krishnendu', 'qualification' => 'M.A (C.U.), Ph.D. (CU)'],
                    ['name' => 'Singhania, Nitin', 'qualification' => 'IAS'],
                    ['name' => 'Saha, Sagnik', 'qualification' => 'M.A (JU), M.Phil (UoH)'],
                ],
            ],
            [
                'subject' => 'Internal Security & Disaster Management',
                'faculty' => [
                    ['name' => 'Raza, Syed Waquar', 'qualification' => 'IPS'],
                ],
            ],
            [
                'subject' => 'Law',
                'faculty' => [
                    ['name' => 'Bhatt, Sandeepa', 'qualification' => 'LL.M. (UOM), Ph.D. (UOM)'],
                    ['name' => 'Sen, Shameek', 'qualification' => 'LL.M. (NUJS), M.Phil. (NUJS), Ph.D. (NUJS)'],
                ],
            ],
            [
                'subject' => 'Political Science and International Relations',
                'faculty' => [
                    ['name' => 'Chatterjee, Shibashis', 'qualification' => 'MA (JU), Ph.D (JU)'],
                    ['name' => 'Majumdar, Anindya Jyoti', 'qualification' => 'M.Phil (JNU), Ph.D. (JNU)'],
                    ['name' => 'Mukherjee, Krishnamurari', 'qualification' => 'M.Phil (DU), Ph.D. (DU)'],
                    ['name' => 'Roy, Ankita', 'qualification' => 'MA (JU), Ph.D (JU)'],
                ],
            ],
            [
                'subject' => 'Psychology',
                'faculty' => [
                    ['name' => 'Yadav, Jitin', 'qualification' => 'IAS'],
                ],
            ],
            [
                'subject' => 'Public Administration',
                'faculty' => [
                    ['name' => 'Chakraborty, Shiladitya', 'qualification' => 'M.A (CU), Ph.D. (KU)'],
                ],
            ],
            [
                'subject' => 'Sociology',
                'faculty' => [
                    ['name' => 'Roy, Pinaki', 'qualification' => 'MA (JNU), M.Phil(JU)'],
                ],
            ],
            [
                'subject' => 'Zoology',
                'faculty' => [
                    ['name' => 'Saha, Indraneel', 'qualification' => 'M.sc (CU), Ph.D. (CU)'],
                ],
            ],
        ];

        DB::transaction(function () use ($optionalPapers): void {
            $index = 1;
            foreach ($optionalPapers as $group) {
                $subject = $group['subject'];
                foreach ($group['faculty'] as $member) {
                    $code = 'FAC-OPT-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT);
                    $index++;

                    Faculty::updateOrCreate(
                        ['faculty_code' => $code],
                        [
                            'name' => $member['name'],
                            'qualification' => $member['qualification'],
                            'department' => $subject,
                            'specialization' => $subject,
                            'designation' => 'Optional Paper Faculty',
                            'faculty_type' => 'visiting',
                            'subjects' => [$subject],
                            'bio' => "Faculty for {$subject} at Satyendra Nath Tagore Civil Services Study Centre (https://csscwb.in).",
                            'status' => 'active',
                        ]
                    );
                }
            }
        });
    }
}
