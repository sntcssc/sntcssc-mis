<?php

use App\Models\Setting;
use App\Models\Team;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Toast;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

new class extends Component {
    public Team $team;

    public ?int $memberId = null;

    public string $memberName = '';

    public string $modalName = 'remove-member';

    public function mount(
        Team $team,
        ?int $memberId = null,
        ?string $memberName = null,
        ?string $modalName = null,
    ): void
    {
        abort_unless(Setting::teamsEnabled(), 403, __('Team functionality is currently disabled in system settings.'));
        abort_unless(Auth::user()?->isAdmin(), 403, __('Team functionality is strictly restricted to administrators.'));
        $this->team = $team;
        $this->memberId = $memberId;
        $this->memberName = $memberName ?? '';
        $this->modalName = $modalName ?? ($memberId ? "remove-member-{$memberId}" : 'remove-member');
    }

    public function removeMember(): void
    {
        abort_unless(Setting::teamsEnabled(), 403, __('Team functionality is currently disabled in system settings.'));
        abort_unless(Auth::user()?->isAdmin(), 403, __('Team functionality is strictly restricted to administrators.'));
        Gate::authorize('removeMember', $this->team);

        $user = User::findOrFail($this->memberId);

        if ($this->memberName === '') {
            $this->memberName = $user->name;
        }

        try {
            DB::transaction(function () use ($user) {
                $this->team->memberships()
                    ->where('user_id', $user->id)
                    ->delete();

                if ($user->isCurrentTeam($this->team)) {
                    $user->switchTeam($user->personalTeam());
                }

                AuditLogService::log(
                    event: 'team_member_removed',
                    description: "Removed member '{$user->name}' (ID: {$user->id}) from team '{$this->team->name}'.",
                    auditable: $this->team,
                    oldValues: ['user_id' => $user->id, 'name' => $user->name],
                    userId: Auth::id(),
                    teamId: $this->team->id,
                );
            });

            $this->dispatch('close-modal', name: $this->modalName);

            Toast::dispatch($this, 'success', __('Member removed.'));

            $this->redirectRoute('teams.edit', ['team' => $this->team->slug], navigate: true);
        } catch (\Throwable $e) {
            Log::error('Failed to remove team member: '.$e->getMessage(), ['team_id' => $this->team->id, 'user_id' => $this->memberId, 'exception' => $e]);
            Toast::dispatch($this, 'error', __('Failed to remove member. Please try again.'));
        }
    }
}; ?>

<x-ui.modal :name="$modalName" max-width="max-w-md" :title="__('Remove team member')">
    <form wire:submit="removeMember" class="space-y-5">
        <p class="text-sm text-muted-foreground">
            {{ __('Are you sure you want to remove :name from this team?', ['name' => $memberName]) }}
        </p>

        <div class="flex justify-end gap-2">
            <x-ui.button variant="outline" type="button" x-data x-on:click="$store.modals.close('{{ $modalName }}')">
                {{ __('Cancel') }}
            </x-ui.button>
            <x-ui.button variant="destructive" type="submit" data-test="remove-member-confirm">{{ __('Remove member') }}</x-ui.button>
        </div>
    </form>
</x-ui.modal>
