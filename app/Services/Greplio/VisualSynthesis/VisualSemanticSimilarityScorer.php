<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20D — local semantic similarity scorer contract.
 *
 * Goal: independent image<->post semantic score (EN + RO) without API cost
 * per candidate. V1 keeps the pixel VLM judge as the primary scorer and
 * records this contract + availability probe; a local SigLIP2 encoder may be
 * enabled later when a runtime is operationally deployable.
 *
 * @return array{available: bool, provider: string, score: ?float, reason: string, at: string}
 */
interface VisualSemanticSimilarityScorer
{
    public function score(string $imagePath, string $targetText): array;
}
