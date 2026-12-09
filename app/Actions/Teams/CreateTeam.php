<?php

namespace App\Actions\Teams;

use App\Enums\TeamRole;
use App\Models\Setting;
use App\Models\Team;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CreateTeam
{
    /**
     * Create a new team and add the user as owner.
     */
    public function handle(User $user, string $name, bool $isPersonal = false): Team
    {
        if (! $isPersonal) {
            abort_unless(Setting::teamsEnabled(), 403, __('Team creation is currently disabled in system settings.'));
            abort_unless($user->isAdmin(), 403, __('Only administrators can create teams.'));
            abort_unless($user->hasRole('Super Administrator') || $user->can('teams.create'), 403, __('You do not have permission to create teams.'));
        } elseif (! Setting::teamsEnabled()) {
            $existingTeam = Team::where('slug', 'sntcssc')
                ->orWhere('slug', 'super-admins-team')
                ->orWhere('is_personal', false)
                ->oldest('id')
                ->first() ?? Team::oldest('id')->first();

            if ($existingTeam) {
                $user->assignToTeam($existingTeam, TeamRole::Member);

                return $existingTeam;
            }
        }

        try {
            return DB::transaction(function () use ($user, $name, $isPersonal) {
                $team = Team::create([
                    'name' => $name,
                    'is_personal' => $isPersonal,
                    'created_by' => $user->id,
                ]);

                $team->memberships()->create([
                    'user_id' => $user->id,
                    'role' => TeamRole::Owner,
                ]);

                $user->switchTeam($team);

                AuditLogService::log(
                    event: 'team_created',
                    description: "Created team '{$team->name}' (Slug: {$team->slug}).",
                    auditable: $team,
                    newValues: [
                        'name' => $team->name,
                        'slug' => $team->slug,
                        'is_personal' => $team->is_personal,
                    ],
                    userId: $user->id,
                    teamId: $team->id,
                );

                return $team;
            });
        } catch (Throwable $e) {
            Log::error('Failed to create team: '.$e->getMessage(), [
                'user_id' => $user->id,
                'team_name' => $name,
                'exception' => $e,
            ]);

            throw $e;
        }
    }
}
