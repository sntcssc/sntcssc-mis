<?php

namespace App\Policies;

use App\Enums\TeamPermission;
use App\Models\Setting;
use App\Models\Team;
use App\Models\User;

class TeamPolicy
{
    /**
     * Perform pre-authorization checks.
     * All team functionality is strictly restricted to administrators and requires Teams to be enabled.
     */
    public function before(User $user, string $ability): ?bool
    {
        if (! Setting::teamsEnabled()) {
            return false;
        }

        if (! $user->isAdmin()) {
            return false;
        }

        return null;
    }

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() && ($user->hasRole('Super Administrator') || $user->can('teams.view'));
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Team $team): bool
    {
        return $user->isAdmin() && ($user->hasRole('Super Administrator') || ($user->can('teams.view') && $user->belongsToTeam($team)));
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->isAdmin() && ($user->hasRole('Super Administrator') || $user->can('teams.create'));
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Team $team): bool
    {
        return $user->isAdmin() && ($user->hasRole('Super Administrator') || ($user->can('teams.edit') && $user->hasTeamPermission($team, TeamPermission::UpdateTeam)));
    }

    /**
     * Determine whether the user can leave the team.
     */
    public function leave(User $user, Team $team): bool
    {
        return $user->isAdmin()
            && ! $team->is_personal
            && $user->belongsToTeam($team)
            && ! $user->ownsTeam($team);
    }

    /**
     * Determine whether the user can add a member to the team.
     */
    public function addMember(User $user, Team $team): bool
    {
        return $user->isAdmin() && ($user->hasRole('Super Administrator') || ($user->can('teams.edit') && $user->hasTeamPermission($team, TeamPermission::AddMember)));
    }

    /**
     * Determine whether the user can update a member's role in the team.
     */
    public function updateMember(User $user, Team $team): bool
    {
        return $user->isAdmin() && ($user->hasRole('Super Administrator') || ($user->can('teams.edit') && $user->hasTeamPermission($team, TeamPermission::UpdateMember)));
    }

    /**
     * Determine whether the user can remove a member from the team.
     */
    public function removeMember(User $user, Team $team): bool
    {
        return $user->isAdmin() && ($user->hasRole('Super Administrator') || ($user->can('teams.edit') && $user->hasTeamPermission($team, TeamPermission::RemoveMember)));
    }

    /**
     * Determine whether the user can invite members to the team.
     */
    public function inviteMember(User $user, Team $team): bool
    {
        return $user->isAdmin() && ($user->hasRole('Super Administrator') || ($user->can('teams.edit') && $user->hasTeamPermission($team, TeamPermission::CreateInvitation)));
    }

    /**
     * Determine whether the user can cancel invitations.
     */
    public function cancelInvitation(User $user, Team $team): bool
    {
        return $user->isAdmin() && ($user->hasRole('Super Administrator') || ($user->can('teams.edit') && $user->hasTeamPermission($team, TeamPermission::CancelInvitation)));
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Team $team): bool
    {
        return $user->isAdmin()
            && ! $team->is_personal
            && ($user->hasRole('Super Administrator') || ($user->can('teams.delete') && $user->hasTeamPermission($team, TeamPermission::DeleteTeam)));
    }
}
