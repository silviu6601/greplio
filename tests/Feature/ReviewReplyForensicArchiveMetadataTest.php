<?php

namespace Tests\Feature;

use App\Services\Greplio\Forensics\ReviewReplyForensicArchiveMetadata;
use App\Services\Greplio\Forensics\ReviewReplyForensicArchiveService;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Step 25C — archive truth regression.
 *
 * The Step25B.4 package identified itself as "Step 25A.2" in its README and
 * executive summary and reported a HEAD that was not the HEAD of the code that
 * built it. These tests fail if a package can again (a) claim a previous step or
 * (b) collapse BENCHMARK_CODE_HEAD / ARCHIVE_GENERATED_AT_HEAD / WORKTREE_STATE
 * into one silent "HEAD".
 */
class ReviewReplyForensicArchiveMetadataTest extends FeatureTest
{
    /** @var array<int, string> */
    private array $tempPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->tempPaths as $path) {
            if (File::exists($path)) {
                File::delete($path);
            }
        }

        config()->offsetUnset('services.greplio.review_reply_archive.step');

        parent::tearDown();
    }

    public function test_the_package_identity_is_the_current_step_and_not_a_previous_step(): void
    {
        $metadata = app(ReviewReplyForensicArchiveMetadata::class);

        $this->assertStringContainsString('Step25C', $metadata->stepName());
        $this->assertDoesNotMatchRegularExpression('/^step\s*25[ab]/i', $metadata->stepName());

        config()->set('services.greplio.review_reply_archive.step', 'Step25C.2 — Reviews UX');
        $this->assertSame('Step25C.2 — Reviews UX', $metadata->stepName());
    }

    public function test_a_package_that_identifies_itself_as_a_previous_step_is_refused(): void
    {
        config()->set('services.greplio.review_reply_archive.step', 'Step25A.2 — final forensic review-reply audit');

        $metadata = app(ReviewReplyForensicArchiveMetadata::class);
        $truth = $metadata->truth($this->facts());

        $this->assertSame('Step25A.2 — final forensic review-reply audit', $truth['step']);

        try {
            $metadata->assertTruthful($truth);
            $this->fail('A previous-step package label must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('previous-step label', $exception->getMessage());
        }
    }

    public function test_a_package_that_cannot_state_its_head_is_refused(): void
    {
        $metadata = app(ReviewReplyForensicArchiveMetadata::class);
        $truth = $metadata->truth(['head' => null, 'branch' => 'main']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ARCHIVE_GENERATED_AT_HEAD');

        $metadata->assertTruthful($truth);
    }

    public function test_benchmark_head_archive_head_and_worktree_state_are_recorded_separately(): void
    {
        $marker = $this->markerFile([
            'head' => 'benchmark0000000000000000000000000000000000',
            'branch' => 'main',
            'dirty' => false,
            'recorded_at_utc' => '2026-09-15T10:00:00Z',
            'step' => 'Step25B.4',
        ]);

        $metadata = app(ReviewReplyForensicArchiveMetadata::class);
        $truth = $metadata->truth($this->facts(), $marker);

        $this->assertSame('benchmark0000000000000000000000000000000000', $truth['benchmark_code_head']);
        $this->assertSame($this->facts()['head'], $truth['archive_generated_at_head']);
        $this->assertNotSame($truth['benchmark_code_head'], $truth['archive_generated_at_head']);
        $this->assertTrue($truth['worktree_state']['dirty']);
        $this->assertSame(2, $truth['worktree_state']['changed_files']);
        $this->assertSame(hash('sha256', $this->facts()['git_status']), $truth['worktree_state']['digest']);
        $this->assertSame('main', $truth['worktree_state']['branch']);

        $this->assertNotNull($truth['current_git_head']);
        $this->assertStringContainsString('BENCHMARK_CODE_HEAD differs from ARCHIVE_GENERATED_AT_HEAD', implode(' ', $truth['warnings']));

        $metadata->assertTruthful($truth);
    }

    public function test_an_unknown_benchmark_head_is_stated_as_unknown_instead_of_guessed(): void
    {
        $metadata = app(ReviewReplyForensicArchiveMetadata::class);
        $truth = $metadata->truth($this->facts(), $this->markerFile([]));

        $this->assertNull($truth['benchmark_code_head']);
        $this->assertStringContainsString('BENCHMARK_CODE_HEAD is not recorded', implode(' ', $truth['warnings']));
        $this->assertStringContainsString('BENCHMARK_CODE_HEAD: `unknown`', implode("\n", $metadata->describe($truth)));
    }

    public function test_the_published_package_name_belongs_to_the_current_step(): void
    {
        $this->assertStringContainsString('step25c', ReviewReplyForensicArchiveService::ARCHIVE_NAME);
        $this->assertStringContainsString('step25c', ReviewReplyForensicArchiveService::ROOT_DIR_NAME);
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        return [
            'head' => 'archive000000000000000000000000000000000000',
            'branch' => 'main',
            'git_status' => " M app/Example.php\n?? app/New.php\n",
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function markerFile(array $payload): string
    {
        $directory = storage_path('app/greplio/review/private/forensic-step25c-test');
        File::ensureDirectoryExists($directory, 0755, true);

        $path = $directory.'/'.ReviewReplyForensicArchiveMetadata::BENCHMARK_CODE_STATE_FILE;
        File::put($path, json_encode($payload, JSON_PRETTY_PRINT)."\n");
        $this->tempPaths[] = $path;

        return $path;
    }
}
