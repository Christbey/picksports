<?php

namespace App\Http\Controllers\Auth;

use App\Models\Group;
use App\Models\GroupJoinLink;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GroupJoinLinkController
{
    public function show(Request $request, string $token): RedirectResponse
    {
        $joinLink = GroupJoinLink::query()
            ->with('group')
            ->where('token', $token)
            ->firstOrFail();

        abort_unless($joinLink->isActive(), 404);

        if ($request->user()) {
            self::joinGroup($joinLink->group, $request->user());

            return redirect()->route('march-madness-bracket')
                ->with('status', "Joined {$joinLink->group->name}.");
        }

        $request->session()->put('group_join_link.token', $joinLink->token);
        $request->session()->put('group_join_link.redirect_to', route('march-madness-bracket', absolute: false));

        return redirect("/register?join={$joinLink->token}");
    }

    public static function joinGroup(Group $group, User $user): void
    {
        $group->getConnection()->transaction(function () use ($group, $user): void {
            $lockedGroup = Group::query()->lockForUpdate()->findOrFail($group->id);
            if ($lockedGroup->users()->where('users.id', $user->id)->lockForUpdate()->first() !== null) {
                return;
            }

            $lockedGroup->users()->attach($user->id, [
                'role' => (int) $lockedGroup->owner_id === (int) $user->id ? 'owner' : 'member',
                'joined_at' => now(),
            ]);
        });
    }
}
