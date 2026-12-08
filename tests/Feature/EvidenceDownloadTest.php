<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EvidenceDownloadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::disk('local')->put('private/evidence/fixture.zip', 'fixture-bytes');
    }

    public function test_signed_url_downloads_evidence_archive(): void
    {
        $url = URL::temporarySignedRoute('evidence.download', now()->addMinute(), [
            'file' => 'fixture.zip',
        ]);

        $response = $this->get($url);

        $response->assertOk();
        $response->assertHeader('content-disposition', 'attachment; filename=fixture.zip');
        $this->assertSame('fixture-bytes', $response->streamedContent());
    }

    public function test_unsigned_url_is_rejected(): void
    {
        $this->get(route('evidence.download', ['file' => 'fixture.zip']))
            ->assertForbidden();
    }

    public function test_missing_file_returns_not_found(): void
    {
        $url = URL::temporarySignedRoute('evidence.download', now()->addMinute(), [
            'file' => 'missing.zip',
        ]);

        $this->get($url)->assertNotFound();
    }

    public function test_disallowed_extension_is_rejected(): void
    {
        $url = URL::temporarySignedRoute('evidence.download', now()->addMinute(), [
            'file' => 'secret.txt',
        ]);

        $this->get($url)->assertNotFound();
    }
}
