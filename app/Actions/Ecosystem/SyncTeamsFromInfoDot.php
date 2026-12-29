<?php

namespace App\Actions\Ecosystem;

use App\Models\Team;
use App\Models\User;
use App\Support\TakeTurns;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Jetstream\Jetstream;

/**
 * Applies the companies InfoDot says a person belongs to, on every sign-in.
 *
 * A company here is a team linked to an InfoDot team by uuid. Rules:
 * - Only people InfoDot lists as owner or admin of a company create its team here;
 *   an ordinary member is attached once it exists, so a member can never become
 *   the local owner of someone else's company.
 * - Membership and role follow InfoDot (owner and admin become admin, editor stays
 *   editor, anything else the least powerful role this app has).
 * - Companies InfoDot no longer lists for the person are detached, so removing
 *   someone in InfoDot removes their access here at their next sign-in.
 * - The company InfoDot says is active becomes the person's current team.
 * - Personal teams are never linked or removed.
 * - (R-50) A company InfoDot marks `entitled: false` for this platform is left exactly as it is here: not created, not
 *   renamed, no role change, and it cannot be or stay the person's current company. Their existing membership and data
 *   are untouched. An answer without the `entitled` key (an older InfoDot) is treated as before.
 */
class SyncTeamsFromInfoDot
{
    /**
     * @param  array<string, mixed>  $identity  the redeem response
     * @param  bool  $followActive  what belongs to a sign-in: the company InfoDot says is active becomes the current
     *                              team, and a person on a company without the platform is moved off it (R-81: false
     *                              when the same rules are applied during a session, where the person stays where
     *                              they are working)
     */
    public function __invoke(User $user, array $identity, bool $followActive = true): void
    {
        $listed = collect($identity['teams'] ?? [])
            ->filter(fn ($t) => is_array($t) && filled($t['uuid'] ?? null) && ! ($t['personal'] ?? false))
            ->keyBy('uuid');

        // Exactly true admits; the key being absent admits as before; anything else present is a refusal.
        $admitted = $listed->filter(fn ($t) => ! array_key_exists('entitled', $t) || $t['entitled'] === true);
        $refused = $listed->keys()->diff($admitted->keys())->all();

        TakeTurns::on($user, function () use ($user, $listed, $admitted, $refused, $identity, $followActive) {
            $this->holdTheirCompanies($user, $listed->keys()->all());

            foreach ($admitted as $uuid => $info) {
                $this->apply($user, (string) $uuid, $info);
                $this->forgetCachedTeams($user);
            }

            $this->revoke($user, $listed->keys()->all());
            $this->forgetCachedTeams($user);

            if (! $followActive) {
                return;
            }

            $active = $identity['current_team_uuid'] ?? null;
            $team = $active && $admitted->has($active) ? Team::where('infodot_team_uuid', $active)->first() : null;

            if ($team && $user->belongsToTeam($team)) {
                $user->switchTeam($team);

                return;
            }

            // Left over from an earlier sign-in: the person's current company here is one InfoDot now refuses. Move them
            // to a company it admits, or to their personal team.
            $current = $user->currentTeam;

            // The same when they are on a personal team that InfoDot says does not hold this platform.
            $personalClosed = collect($identity['teams'] ?? [])->contains(fn ($t) => is_array($t) && ($t['personal'] ?? false)
                && array_key_exists('entitled', $t) && $t['entitled'] !== true);

            if ($personalClosed && (! $current instanceof Team || blank($current->infodot_team_uuid))) {
                $company = $user->allTeams()->first(fn ($t) => $admitted->has((string) $t->infodot_team_uuid));

                if ($company) {
                    $user->switchTeam($company);
                }

                return;
            }

            if ($current instanceof Team && in_array($current->infodot_team_uuid, $refused, true)) {
                $next = $user->allTeams()->first(fn ($t) => $admitted->has((string) $t->infodot_team_uuid))
                    ?? $user->allTeams()->first(fn ($t) => $t->personal_team);

                if ($next) {
                    $user->switchTeam($next);
                }
            }
        }, $user);
    }

    /**
     * Colleagues can sign in at the same moment. Who owns a company and who can take it over is decided by one of them at a time, or a company
     * could be handed to someone who is just leaving it.
     *
     * @param  list<int|string>  $named
     */
    private function holdTheirCompanies(User $user, array $named): void
    {
        $this->forgetCachedTeams($user);
        DB::table('teams')->whereIn('id', $user->allTeams()->pluck('id')->all())->orWhereIn('infodot_team_uuid', array_map('strval', $named))
            ->orderBy('id')->lockForUpdate()->pluck('id');
        $this->forgetCachedTeams($user);
    }

    /** Membership checks read relations cached on the model; reload after changing them. */
    private function forgetCachedTeams(User $user): void
    {
        $user->unsetRelation('teams')->unsetRelation('ownedTeams')->unsetRelation('currentTeam');
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function apply(User $user, string $uuid, array $info): void
    {
        $role = (string) ($info['role'] ?? '');
        $team = Team::where('infodot_team_uuid', $uuid)->first();

        if (! $team) {
            if (! in_array($role, ['owner', 'admin'], true)) {
                return;
            }

            try {
                $team = DB::transaction(fn () => Team::forceCreate([
                    'user_id' => $user->id,
                    'name' => (string) ($info['name'] ?? 'Company'),
                    'personal_team' => false,
                    'infodot_team_uuid' => $uuid,
                ]));
            } catch (UniqueConstraintViolationException) {
                // A colleague signed in at the same moment and opened it: this person joins it.
                $team = Team::where('infodot_team_uuid', $uuid)->lockForUpdate()->firstOrFail();
            }
        } elseif (filled($info['name'] ?? null) && $team->name !== $info['name']) {
            $team->forceFill(['name' => $info['name']])->save();
        }

        if ($team->user_id === $user->id) {
            return; // the local owner needs no membership row
        }

        $localRole = $this->localRole($role);

        if ($user->belongsToTeam($team)) {
            $team->users()->updateExistingPivot($user->id, ['role' => $localRole]);
        } else {
            $team->users()->attach($user->id, ['role' => $localRole]);
        }
    }

    /**
     * @param  list<string>  $keep
     */
    private function revoke(User $user, array $keep): void
    {
        $stale = $user->allTeams()->filter(fn ($team) => filled($team->infodot_team_uuid) && ! in_array($team->infodot_team_uuid, $keep, true));

        foreach ($stale as $team) {
            if ($team->user_id === $user->id) {
                // Cannot detach a team's owner; surface it instead of leaving it silent.
                Log::warning('InfoDot no longer lists a company this person owns locally.', ['team_id' => $team->id, 'user_id' => $user->id]);

                continue;
            }

            $team->users()->detach($user->id);

            if ($user->current_team_id === $team->id) {
                $user->forceFill(['current_team_id' => null])->save();
            }
        }
    }

    private function localRole(string $infodotRole): string
    {
        $wanted = in_array($infodotRole, ['owner', 'admin'], true) ? 'admin' : ($infodotRole === 'editor' ? 'editor' : 'viewer');

        return Jetstream::findRole($wanted) ? $wanted : 'editor';
    }
}
