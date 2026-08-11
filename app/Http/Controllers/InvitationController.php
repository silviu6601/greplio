<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class InvitationController extends Controller
{
    public function index(Request $request)
    {
        return view('invitations.index', [
            'invitationUuid' => $request->query('invitation_uuid'),
        ]);
    }
}
