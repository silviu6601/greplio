<?php

namespace App\Services\Greplio\VisualSynthesis;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Step 20E — blind post<->image match test.
 *
 * Five post kernels and five generated images are presented WITHOUT pairing
 * information (order is shuffled server-side). The evaluator predicts which
 * image belongs to which post, yielding a confusion matrix, MATCH_ACCURACY
 * and CROSS_BATCH_VISUAL_SIMILARITY. Confidence is never fabricated.
 *
 * @param  array<int, array{post_id: int, semantic_target: string, label: string}>  $posts
 * @param  array<int, string>  $imagePaths  keyed by post_id
 * @return array<string, mixed>
 */
class BlindPostImageMatchingService
{
    public function match(array $posts, array $imagePaths): array
    {
        $count = count($posts);
        if ($count !== count($imagePaths) || $count < 2 || $count > 5) {
            throw new RuntimeException('blind_match_requires_between_two_and_five_posts_and_images');
        }

        $shuffle = $this->shuffleLabels(array_keys($imagePaths));
        $imageLabels = [];
        foreach ($shuffle as $index => $postId) {
            $imageLabels['IMAGE_'.chr(65 + $index)] = (int) $postId;
        }
        $labels = array_keys($imageLabels);

        $response = Http::baseUrl($this->baseUrl())
            ->withToken($this->apiKey())
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.greplio.google_post_vision_timeout', 240))
            ->connectTimeout((int) config('services.greplio.google_post_vision_connect_timeout', 10))
            ->post('/chat/completions', [
                'model' => (string) config('services.greplio.google_post_vision_model', 'gpt-4.1'),
                'messages' => [[
                    'role' => 'user',
                    'content' => array_merge(
                        [['type' => 'text', 'text' => $this->prompt($posts)]],
                        array_map(function (string $path, string $label): array {
                            if (! is_file($path)) {
                                throw new RuntimeException('blind_match_image_missing:'.$label);
                            }
                            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'image/png';

                            return [
                                'type' => 'image_url',
                                'image_url' => [
                                    'url' => 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path)),
                                    'detail' => 'low',
                                ],
                            ];
                        }, array_values(array_map(fn (int $postId): string => (string) $imagePaths[$postId], array_values($imageLabels))), $labels),
                    ),
                ]],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('openai_vision_'.$response->status());
        }

        $content = trim((string) ($response->json('choices.0.message.content') ?? ''));
        $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
        $content = preg_replace('/\s*```$/i', '', $content);
        $decoded = json_decode((string) $content, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('blind_match_invalid_structured_output');
        }

        return $this->summarize($posts, $imageLabels, $decoded);
    }

    /**
     * @param  array<int, array{post_id: int, semantic_target: string, label: string}>  $posts
     */
    private function prompt(array $posts): string
    {
        $count = count($posts);
        $kernelLines = array_map(fn (array $post): string => 'POST '.$post['post_id'].': '.$post['semantic_target'], $posts);
        $kernelText = implode("\n", $kernelLines);

        return $count.' social-media posts and '.$count.' marketing images are listed below. The images are shuffled and are NOT paired with posts in order.'
            ." You must match each IMAGE label to the single most likely POST id based on the pixels.\n\n"
            ."POST SEMANTIC TARGETS:\n{$kernelText}\n\n"
            ."IMAGES are labelled IMAGE_A..IMAGE_E in shuffled order.\n\n"
            .'Return JSON only with keys: '
            .'matches (object keyed by IMAGE_A..IMAGE_E; each value {predicted_post_id: int, confidence: LOW/MEDIUM/HIGH, evidence: array of short pixel-based reasons}), '
            .'cross_batch_visual_similarity (LOW, MEDIUM or HIGH — how interchangeable the five images look as a set), '
            .'notes (short). '
            .'Strict: if several images look plausible for several posts, say so honestly in notes and keep confidence LOW. '
            .'Photographic beauty alone must not determine the match; look for post-specific visible hooks (objects, actions, decor, setting).';
    }

    /**
     * @param  array<int, array{post_id: int, semantic_target: string, label: string}>  $posts
     * @param  array<string, int>  $imageLabels
     * @param  array<string, mixed>  $decoded
     * @return array<string, mixed>
     */
    private function summarize(array $posts, array $imageLabels, array $decoded): array
    {
        $postIds = array_column($posts, 'post_id');
        $matches = is_array($decoded['matches'] ?? null) ? $decoded['matches'] : [];
        $rows = [];
        $correct = 0;
        $total = count($imageLabels);

        foreach ($imageLabels as $label => $actualPostId) {
            $predicted = (int) ($matches[$label]['predicted_post_id'] ?? -1);
            $row = [
                'image_label' => $label,
                'actual_post_id' => $actualPostId,
                'predicted_post_id' => in_array($predicted, $postIds, true) ? $predicted : -1,
                'confidence' => (string) ($matches[$label]['confidence'] ?? 'LOW'),
                'evidence' => array_map('strval', (array) ($matches[$label]['evidence'] ?? [])),
                'correct' => $predicted === $actualPostId,
            ];
            if ($row['correct']) {
                $correct++;
            }
            $rows[] = $row;
        }

        $confusion = [];
        foreach ($rows as $row) {
            $confusion[$row['image_label']] = [
                'actual' => $row['actual_post_id'],
                'predicted' => $row['predicted_post_id'],
            ];
        }

        return [
            'match_accuracy' => $total > 0 ? round($correct / $total, 4) : 0,
            'correct_matches' => $correct,
            'total_matches' => $total,
            'confusion_matrix' => $confusion,
            'rows' => $rows,
            'cross_batch_visual_similarity' => (string) ($decoded['cross_batch_visual_similarity'] ?? 'MEDIUM'),
            'notes' => (string) ($decoded['notes'] ?? ''),
            'evaluated_at' => now()->toISOString(),
        ];
    }

    /**
     * @param  array<int, int>  $postIds
     * @return array<int, int>
     */
    protected function shuffleLabels(array $postIds): array
    {
        $shuffled = $postIds;
        $seed = (int) (now()->format('YmdHi') % 7919);
        mt_srand($seed);
        shuffle($shuffled);
        mt_srand();

        return $shuffled;
    }

    private function baseUrl(): string
    {
        return (string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1');
    }

    private function apiKey(): string
    {
        $key = (string) config('services.greplio.openai_api_key');
        if (blank($key)) {
            throw new RuntimeException('openai_api_key_not_configured');
        }

        return $key;
    }
}
