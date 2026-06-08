<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Services\Greplio\ReviewRequestOptOutService;
use Illuminate\Contracts\View\View;

class ReviewRequestOptOutController extends Controller
{
    public function __invoke(string $token, ReviewRequestOptOutService $optOutService): View
    {
        $recipient = $optOutService->optOutEmailByToken($token);

        return view('greplio.review-requests.opt-out', [
            'found' => $recipient !== null,
        ]);
    }
}
