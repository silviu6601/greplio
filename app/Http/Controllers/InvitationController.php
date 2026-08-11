<?php

namespace App\Http\Controllers;

use App\Models\Invitation;
use App\Services\UserService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;

class InvitationController extends Controller
{
    public function __construct(
        private UserService $userService,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        if (! auth()->check()) {
            $intendedUrl = route('invitations', $request->query('invitation_uuid') ? ['invitation_uuid' => $request->query('invitation_uuid')] : []);
            Redirect::setIntendedUrl($intendedUrl);

            $invitationUuid = $request->query('invitation_uuid');
            if ($invitationUuid) {
                $invitation = Invitation::where('uuid', $invitationUuid)->first();

                if ($invitation && $invitation->status === 'pending' && $invitation->expires_at >= now()) {
                    $existingUser = $this->userService->findByEmail($invitation->email);

                    if (! $existingUser) {
                        return redirect()->route('register');
                    }
                }
            }

            return redirect()->route('login');
        }

        return view('invitations.index', [
            'invitationUuid' => $request->query('invitation_uuid'),
        ]);
    }
}
