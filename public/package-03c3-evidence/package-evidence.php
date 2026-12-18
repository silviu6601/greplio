<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\URL;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$root = __DIR__;
$zipRelative = 'greplio-package-03c3-competitor-architecture-correction.zip';
$zipPath = storage_path('app/private/evidence/'.$zipRelative);

app('files')->ensureDirectoryExists(dirname($zipPath));

$zip = new ZipArchive;

if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Unable to create evidence ZIP.');
}

$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

foreach ($iterator as $file) {
    $localPath = $file->getPathname();
    $relative = substr($localPath, strlen($root) + 1);
    $zip->addFile($localPath, $relative);
}

$zip->close();

$hash = hash_file('sha256', $zipPath);
file_put_contents($zipPath.'.sha256', $hash."  {$zipRelative}\n");

$expires = now()->addDays(2);
$signed = URL::temporarySignedRoute('evidence.download', $expires, ['file' => $zipRelative]);

$reportUrls = json_decode(file_get_contents($root.'/report-urls.json'), true) ?: [];
$evaluation = json_decode(file_get_contents($root.'/evaluation.json'), true) ?: [];
$costs = json_decode(file_get_contents($root.'/costs.json'), true) ?: [];

file_put_contents($root.'/delivery.json', json_encode([
    'generated_at' => now()->toIso8601String(),
    'signed_evidence_zip_url' => $signed,
    'signed_evidence_zip_expires_at' => $expires->toIso8601String(),
    'evidence_zip_sha256' => $hash,
    'evidence_zip_bytes' => filesize($zipPath),
    'public_evidence_base' => rtrim((string) config('app.url'), '/').'/package-03c3-evidence',
    'average_structural_score' => $evaluation['average_structural_score'] ?? null,
    'average_reference_score' => $evaluation['average_reference_score'] ?? null,
    'average_ai_score' => $evaluation['average_ai_score'] ?? null,
    'development_cost_usd' => [
        'provider_cost_usd' => $costs['provider_cost_usd'] ?? null,
        'ai_cost_usd' => $costs['ai_cost_usd'] ?? null,
        'evaluation_ai_cost_usd' => $evaluation['judge_cost_usd'] ?? null,
    ],
    'reports' => $reportUrls,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

echo "packaged evidence\n";
echo "zip: {$zipPath}\n";
echo "bytes: ".filesize($zipPath)."\n";
echo "sha256: {$hash}\n";
echo "signed: {$signed}\n";
