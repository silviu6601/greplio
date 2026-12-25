<?php

namespace Tests\Unit;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class CommittedSecretsGuardTest extends TestCase
{
    public function test_report_links_signed_urls_and_bare_tokens_are_refused_without_printing_them(): void
    {
        $token = str_repeat('aB3', 21).'x';
        $diff = "+++ b/docs/note.md\n@@ -0,0 +1,3 @@\n+see https://dev.greplio.com/prospect/report/{$token}\n+{$token}\n+x?expires=1&signature=".str_repeat('a', 64)."\n";

        $process = $this->guard($diff);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('docs/note.md:1: prospect report link', $process->getErrorOutput());
        $this->assertStringContainsString('docs/note.md:2: bare access token', $process->getErrorOutput());
        $this->assertStringContainsString('docs/note.md:3: signed URL', $process->getErrorOutput());
        $this->assertStringNotContainsString($token, $process->getErrorOutput());
    }

    public function test_ordinary_text_is_accepted(): void
    {
        $this->assertSame(0, $this->guard("+++ b/a.md\n@@ -0,0 +1 @@\n+The route is prospect/report/{token}.\n")->getExitCode());
    }

    private function guard(string $diff): Process
    {
        $process = new Process(['python3', '-I', base_path('scripts/check-committed-secrets.py'), '--stdin']);
        $process->setInput($diff);
        $process->run();

        return $process;
    }
}
