<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserParameter;
use Illuminate\Http\Request;
use Illuminate\View\View;

class NotificationPreferenceController extends Controller
{
    public function show(User $user): View
    {
        return view('notification-preferences.business-requests', [
            'user' => $user,
            'disabled' => $this->disabled($user),
            'saved' => false,
        ]);
    }

    public function update(Request $request, User $user): View
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);
        $enabled = (bool) $validated['enabled'];

        UserParameter::query()->updateOrCreate(
            [
                'user_id' => $user->getKey(),
                'name' => 'profile_optimization_emails',
            ],
            [
                'value' => $enabled ? 'enabled' : 'disabled',
            ],
        );

        return view('notification-preferences.business-requests', [
            'user' => $user,
            'disabled' => ! $enabled,
            'saved' => true,
        ]);
    }

    private function disabled(User $user): bool
    {
        return UserParameter::query()
            ->where('user_id', $user->getKey())
            ->where('name', 'profile_optimization_emails')
            ->where('value', 'disabled')
            ->exists();
    }
}
