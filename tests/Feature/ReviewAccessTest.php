<?php

namespace Tests\Feature;

use App\Support\ReviewAccess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReviewAccessTest extends TestCase
{
    public function test_a_report_is_served_only_through_a_valid_unexpired_link_for_its_own_set(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('private/review/candidate/index.html', '<!doctype html><p>Report</p>');
        Storage::disk('local')->put('private/review/other/index.html', 'other');
        Storage::disk('local')->put('private/secret.txt', 'secret');
        $expires = now()->addDay()->getTimestamp();
        $url = ReviewAccess::url('candidate', 'index.html', $expires);

        $response = $this->get($url)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('Report', File::get($response->baseResponse->getFile()->getPathname()));

        $this->get(str_replace('/candidate/', '/other/', $url))->assertForbidden();
        $this->get(ReviewAccess::url('candidate', 'index.html', now()->subMinute()->getTimestamp()))->assertForbidden();
        $this->get(ReviewAccess::url('candidate', '../../secret.txt', $expires))->assertNotFound();
        $this->get('/review-access/candidate/index.html')->assertNotFound();
    }
}
