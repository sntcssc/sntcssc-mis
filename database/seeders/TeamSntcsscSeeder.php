<?php

namespace Database\Seeders;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Services\RbacService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class TeamSntcsscSeeder extends Seeder
{
    /**
     * Run the database seeds to create Team SNTCSSC users and assign roles/permissions.
     */
    public function run(): void
    {
        RbacService::seedDefaults();

        $team = Team::where('slug', 'sntcssc')
            ->orWhere('slug', 'super-admins-team')
            ->first();

        if (! $team) {
            $team = Team::create([
                'name' => 'SNT CSSC',
                'is_personal' => false,
                'slug' => 'sntcssc',
            ]);
        }

        $members = [
            [
                'name' => 'Shri Dushyant Nariala, IAS',
                'first_name' => 'Dushyant',
                'last_name' => 'Nariala',
                'email' => 'chairmancssc@gmail.com',
                'phone' => null,
                'designation' => 'Chairman, SNTCSSC',
                'staff_department' => 'Administration',
                'roles' => ['Super Administrator'],
                'team_role' => TeamRole::Owner,
            ],
            [
                'name' => 'Smt Roshni Sen, IAS (Retd.)',
                'first_name' => 'Roshni',
                'last_name' => 'Sen',
                'email' => 'sen.rosni@gmail.com',
                'phone' => '+919432331563',
                'designation' => 'Consultant, SNTCSSC',
                'staff_department' => 'Administration',
                'roles' => ['Administrator'],
                'team_role' => TeamRole::Admin,
            ],
            [
                'name' => 'Shri Nitin Singhania, IAS',
                'first_name' => 'Nitin',
                'last_name' => 'Singhania',
                'email' => 'nitinsinghania.ca@gmail.com',
                'phone' => '+919711840658',
                'designation' => 'Course Director, SNTCSSC',
                'staff_department' => 'Administration',
                'roles' => ['Administrator', 'Faculty'],
                'team_role' => TeamRole::Admin,
            ],
            [
                'name' => 'Shri Binayak Ghosh Choudhury, WBCS (Exe)',
                'first_name' => 'Binayak',
                'last_name' => 'Ghosh Choudhury',
                'email' => 'jcd@sntcssc.in',
                'phone' => null,
                'designation' => 'Joint Course Director, SNTCSSC',
                'staff_department' => 'Administration',
                'roles' => ['Administrator'],
                'team_role' => TeamRole::Admin,
            ],
            [
                'name' => 'Shri Shahidul Hasan, WBA&AS',
                'first_name' => 'Shahidul',
                'last_name' => 'Hasan',
                'email' => 'fa@sntcssc.in',
                'phone' => '+919830648652',
                'designation' => 'Financial Advisor, SNTCSSC',
                'staff_department' => 'Finance & Accounts',
                'roles' => ['Accountant'],
                'team_role' => TeamRole::Admin,
            ],
            [
                'name' => 'Dr. Kaushik Ghosh',
                'first_name' => 'Kaushik',
                'last_name' => 'Ghosh',
                'email' => 'kaushik.gh@gmail.com',
                'phone' => '+919830419290',
                'designation' => 'Coordinator, SNTCSSC',
                'staff_department' => 'Academic Coordination',
                'roles' => ['Administrator'],
                'team_role' => TeamRole::Admin,
            ],
            [
                'name' => 'Shri Sushobhan Biswas, WBRS',
                'first_name' => 'Sushobhan',
                'last_name' => 'Biswas',
                'email' => 'sushobhangst@gmail.com',
                'phone' => '+919609301174',
                'designation' => 'Faculty, SNTCSSC',
                'staff_department' => 'Academics & Faculty',
                'roles' => ['Faculty'],
                'team_role' => TeamRole::Member,
            ],
            [
                'name' => 'Shri Subhankar Basak',
                'first_name' => 'Subhankar',
                'last_name' => 'Basak',
                'email' => 'subhankarbasakmail@gmail.com',
                'phone' => '+917001399732',
                'designation' => 'Software Support Personnel (SSP), SNTCSSC',
                'staff_department' => 'IT & Software Support',
                'roles' => ['Super Administrator'],
                'team_role' => TeamRole::Admin,
            ],
            [
                'name' => 'Shri Tridip Baidya',
                'first_name' => 'Tridip',
                'last_name' => 'Baidya',
                'email' => 'tridipbaidya143@gmail.com',
                'phone' => '+919830348539',
                'designation' => 'Office Assistant, SNTCSSC',
                'staff_department' => 'Office & Administration',
                'roles' => ['Staff'],
                'team_role' => TeamRole::Member,
            ],
            [
                'name' => 'Shri Sudeb Mondal',
                'first_name' => 'Sudeb',
                'last_name' => 'Mondal',
                'email' => 'smondal.mondal104@gmail.com',
                'phone' => '+918444985049',
                'designation' => 'Library Assistant, SNTCSSC',
                'staff_department' => 'Library',
                'roles' => ['Librarian'],
                'team_role' => TeamRole::Member,
            ],
        ];

        $defaultPassword = Hash::make('Password@1234');

        foreach ($members as $member) {
            $user = User::withTrashed()
                ->where('email', $member['email'])
                ->when($member['phone'] !== null, fn ($q) => $q->orWhere('phone', $member['phone']))
                ->first();

            $attributes = [
                'name' => $member['name'],
                'first_name' => $member['first_name'],
                'last_name' => $member['last_name'],
                'email' => $member['email'],
                'phone' => $member['phone'],
                'whatsapp_no' => $member['phone'],
                'designation' => $member['designation'],
                'staff_department' => $member['staff_department'],
                'status' => 'active',
                'locked_untill' => null,
                'failed_login_attempts' => 0,
                'email_verified_at' => now(),
                'phone_verified_at' => $member['phone'] !== null ? now() : null,
            ];

            if ($user) {
                if ($user->trashed()) {
                    $user->restore();
                }

                $user->update($attributes);
            } else {
                $user = User::create([
                    ...$attributes,
                    'password' => $defaultPassword,
                ]);
            }

            $user->syncRoles($member['roles']);

            $team->members()->syncWithoutDetaching([
                $user->id => ['role' => $member['team_role']->value],
            ]);

            if (! $user->current_team_id) {
                $user->switchTeam($team);
            }
        }
    }
}
