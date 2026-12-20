<?php

namespace App\Domain\Businesses\Actions;

use App\Domain\Businesses\TeamRuleViolation;
use App\Enums\BusinessRole;
use App\Models\Business;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives someone on the team a new password, when they have forgotten theirs.
 *
 * A login belongs to a person, not to a business. Someone who also works for
 * another business would have that door opened too, so their password is the
 * App Owner's to reset.
 */
class ResetMemberPassword
{
    public function handle(Business $business, User $member, string $password, User $by): void
    {
        if ($member->is($by)) {
            throw new TeamRuleViolation('Change your own password from your profile.');
        }

        // Asked of the membership itself, so a switched-off owner counts too.
        if ($member->businesses()->find($business->id)?->pivot->role === BusinessRole::Owner) {
            throw new TeamRuleViolation("{$member->name} is an owner too. Ask the App Owner to reset this password.");
        }

        if ($member->isPlatformAdmin() || $member->businesses()->where('businesses.id', '!=', $business->id)->exists()) {
            throw new TeamRuleViolation("{$member->name} also has access outside this business. Ask the App Owner to reset this password.");
        }

        DB::transaction(function () use ($business, $member, $password, $by) {
            // Whoever is signed in with the old password is signed out: the
            // device it was used on is no longer theirs, nor is "remember me".
            $member->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
                'signin_device' => (string) Str::uuid(),
            ])->save();

            activity()
                ->performedOn($business)
                ->causedBy($by)
                ->withProperties(['member' => $member->email])
                ->event('team.password_reset')
                ->log("{$member->name}: password reset");
        });
    }
}
