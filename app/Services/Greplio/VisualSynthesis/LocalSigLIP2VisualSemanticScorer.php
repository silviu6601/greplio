<?php

namespace App\Services\Greplio\VisualSynthesis;

use RuntimeException;

/**
 * Step 20D — local SigLIP2 semantic scorer probe.
 *
 * The scorer NEVER fabricates a number. When the optional local runtime is
 * not enabled or not present it returns available=false with the reason, and
 * the pipeline then relies on the pixel VLM judge (documented as the V1
 * primary semantic scorer).
 */
final class LocalSigLIP2VisualSemanticScorer implements VisualSemanticSimilarityScorer
{
    public function score(string $imagePath, string $targetText): array
    {
        $at = now()->toISOString();
        $enabled = (bool) config('services.greplio.visual_semantic_scorer.local_siglip2_enabled', false);
        if (! $enabled) {
            return $this->unavailable($at, 'local_siglip2_disabled_v1');
        }

        $python = (string) config('services.greplio.visual_semantic_scorer.python_binary', 'python3');
        $check = @shell_exec(escapeshellarg($python).' -c "import torch, onnxruntime, transformers" 2>&1');
        if (! is_string($check) || trim($check) !== '') {
            return $this->unavailable($at, 'local_siglip2_runtime_missing_v1');
        }

        $model = (string) config('services.greplio.visual_semantic_scorer.siglip2_model_path', '');
        if ($model === '' || ! is_dir($model)) {
            return $this->unavailable($at, 'local_siglip2_model_missing_v1');
        }

        if (! is_file($imagePath)) {
            throw new RuntimeException('Image file does not exist.');
        }

        $script = (string) config('services.greplio.visual_semantic_scorer.script_path', '');
        if ($script === '' || ! is_file($script)) {
            return $this->unavailable($at, 'local_siglip2_script_missing_v1');
        }

        $output = @shell_exec(
            escapeshellarg($python).' '.escapeshellarg($script)
            .' '.escapeshellarg($imagePath)
            .' '.escapeshellarg($targetText)
            .' 2>&1'
        );
        $score = is_string($output) ? (float) trim($output) : 0.0;
        if (! is_string($output) || trim($output) === '' || ! is_numeric(trim($output))) {
            return $this->unavailable($at, 'local_siglip2_inference_failed_v1');
        }

        return [
            'available' => true,
            'provider' => 'local_siglip2',
            'score' => max(0.0, min(1.0, $score)),
            'reason' => 'local_siglip2_v1',
            'at' => $at,
        ];
    }

    /**
     * @return array{available: bool, provider: string, score: null, reason: string, at: string}
     */
    private function unavailable(string $at, string $reason): array
    {
        return [
            'available' => false,
            'provider' => 'local_siglip2',
            'score' => null,
            'reason' => $reason,
            'at' => $at,
        ];
    }
}
