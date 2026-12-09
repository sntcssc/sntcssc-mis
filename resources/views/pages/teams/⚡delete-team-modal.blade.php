<?php

use App\Data\UserTeam;
use App\Models\Setting;
use App\Models\Team;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Toast;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public Team $team;

    public string $deleteName = '';

    public function mount(Team $team): void
    {
        abort_unless(Setting::teamsEnabled(), 403, __('Team functionality is currently disabled in system settings.'));
        abort_unless(Auth::user()?->isAdmin(), 403, __('Team functionality is strictly restricted to administrators.'));
        $this->team = $team;
    }

    #[Computed]
    public function deleteConfirmLabel(): string
    {
        return __('Type ":name" to confirm', ['name' => $this->team->name]);
    }

    public function deleteTeam(): void
    {
        abort_unless(Setting::teamsEnabled(), 403, __('Team functionality is currently disabled in system settings.'));
        abort_unless(Auth::user()?->isAdmin(), 403, __('Team functionality is strictly restricted to administrators.'));
        Gate::authorize('delete', $this->team);

        $validated = $this->validate([
            'deleteName' => ['required', 'string'],
        ]);

        if ($validated['deleteName'] !== $this->team->name) {
            $this->addError('deleteName', __('The team name does not match.'));

            return;
        }

        $user = Auth::user();

        try {
            $fallbackTeam = $user->isCurrentTeam($this->team)
                ? $user->fallbackTeam($this->team)
                : null;

            DB::transaction(function () use ($user) {
                $teamName = $this->team->name;
                $teamSlug = $this->team->slug;
                $teamId = $this->team->id;

                User::where('current_team_id', $teamId)
                    ->where('id', '!=', $user->id)
                    ->each(fn (User $affectedUser) => $affectedUser->switchTeam($affectedUser->personalTeam()));

                $this->team->invitations()->delete();
                $this->team->memberships()->delete();
                $this->team->deleted_by = $user->id;
                $this->team->saveQuietly();
                $this->team->delete();

                AuditLogService::log(
                    event: 'team_soft_deleted',
                    description: "Soft-deleted team '{$teamName}' (Slug: {$teamSlug}).",
                    auditable: $this->team,
                    oldValues: ['name' => $teamName, 'slug' => $teamSlug],
                    userId: $user->id,
                    teamId: $teamId,
                );
            });

            if ($fallbackTeam) {
                $user->switchTeam($fallbackTeam);
            }

            Toast::dispatch($this, 'success', __('Team deleted.'));

            $this->redirectRoute('teams.index', navigate: true);
        } catch (\Throwable $e) {
            Log::error('Failed to delete team: '.$e->getMessage(), ['team_id' => $this->team->id, 'exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to delete team. Please try again.'));
        }
    }

    /**
     * @return Collection<int, UserTeam>
     */
    #[Computed]
    public function otherTeams(): Collection
    {
        return Auth::user()->toUserTeams();
    }
}; ?>

<x-ui.modal name="delete-team" max-width="max-w-md" :title="__('Are you sure?')">
    <form wire:submit="deleteTeam" class="space-y-4">
        <p class="text-sm text-muted-foreground">
            {{ __('This action cannot be undone. This will permanently delete the team ":name".', ['name' => $team->name]) }}
        </p>

        <x-ui.input wire:model="deleteName" :label="$this->deleteConfirmLabel .' *'" required data-test="delete-team-name" :error="$errors->first('deleteName')"/>

        <div class="flex justify-end gap-2 pt-2">
            <x-ui.button variant="outline" type="button" x-data x-on:click="$store.modals.close('delete-team')">
                {{ __('Cancel') }}
            </x-ui.button>
            <x-ui.button variant="destructive" type="submit" data-test="delete-team-confirm">
                {{ __('Delete team') }}
            </x-ui.button>
        </div>
    </form>
</x-ui.modal>
