<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestChannel;
use Illuminate\Support\Str;

class ReviewRequestComplianceValidator
{
    /**
     * @return array{valid: bool, errors: array<int, string>, warnings: array<int, string>}
     */
    public function validateTemplate(string $body, ?string $subject = null, ?string $industry = null, ?string $channel = null): array
    {
        $text = Str::lower(trim($subject.' '.$body));
        $errors = [];
        $warnings = [];

        foreach ($this->unsafePhrases() as $phrase => $message) {
            if (str_contains($text, $phrase)) {
                $errors[] = $message;
            }
        }

        if (! $this->containsReviewLinkToken($body)) {
            $errors[] = 'Template body must include {{Review Link}}.';
        }

        if ($channel === ReviewRequestChannel::SMS && ! $this->containsSmsOptOut($body)) {
            $warnings[] = 'SMS opt-out language will be appended before sending.';
        }

        if ($channel === ReviewRequestChannel::EMAIL && ! $this->containsEmailOptOut($body)) {
            $warnings[] = 'Email opt-out language will be appended before sending.';
        }

        if ($this->isHealthcareOrLegal($industry)) {
            $warnings[] = 'Healthcare/legal review requests must avoid patient, client, appointment, case, or treatment details.';

            foreach ($this->sensitiveTerms() as $term) {
                if (str_contains($text, $term)) {
                    $errors[] = 'Healthcare/legal messages cannot include sensitive terms such as patient, client, appointment, case, treatment, or confidential details.';

                    break;
                }
            }
        }

        return [
            'valid' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    public function containsReviewLinkToken(string $body): bool
    {
        return str_contains(Str::lower($body), '{{review link}}')
            || str_contains(Str::lower($body), '{{reviewlink}}')
            || str_contains(Str::lower($body), '{{review_link}}')
            || str_contains(Str::lower($body), '{review_link}');
    }

    public function containsSmsOptOut(string $body): bool
    {
        $body = Str::lower($body);

        return str_contains($body, 'reply stop')
            || str_contains($body, 'opt out')
            || str_contains($body, 'unsubscribe');
    }

    public function containsEmailOptOut(string $body): bool
    {
        $body = Str::lower($body);

        return str_contains($body, 'opt out')
            || str_contains($body, 'unsubscribe');
    }

    private function isHealthcareOrLegal(?string $industry): bool
    {
        $industry = Str::lower((string) $industry);

        return str_contains($industry, 'health')
            || str_contains($industry, 'medical')
            || str_contains($industry, 'dental')
            || str_contains($industry, 'legal')
            || str_contains($industry, 'law');
    }

    /**
     * @return array<string, string>
     */
    private function unsafePhrases(): array
    {
        return [
            '5-star' => 'Review requests cannot ask for 5-star reviews.',
            'five-star' => 'Review requests cannot ask for five-star reviews.',
            'five star' => 'Review requests cannot ask for five star reviews.',
            'only if happy' => 'Review requests cannot be sent only to happy customers.',
            'happy customers' => 'Review requests cannot target only happy customers.',
            'satisfied customers only' => 'Review requests cannot target only satisfied customers.',
            'if you were happy' => 'Review requests cannot be gated by customer happiness.',
            "if you're happy" => 'Review requests cannot be gated by customer happiness.',
            'if you are happy' => 'Review requests cannot be gated by customer happiness.',
            'if you were satisfied' => 'Review requests cannot be gated by customer satisfaction.',
            'if you are satisfied' => 'Review requests cannot be gated by customer satisfaction.',
            'if you had a good experience' => 'Review requests cannot be gated by customer experience.',
            'google if happy' => 'Review requests cannot gate Google feedback behind private complaint handling.',
            'leave us a positive review' => 'Review requests cannot ask for positive reviews.',
            'positive review' => 'Review requests cannot ask for positive reviews.',
            'great review' => 'Review requests cannot ask for a great review.',
            'gift' => 'Review requests cannot offer gifts or incentives.',
            'discount' => 'Review requests cannot offer discounts or incentives.',
            'reward' => 'Review requests cannot offer rewards or incentives.',
            'free' => 'Review requests cannot offer freebies or incentives.',
            'incentive' => 'Review requests cannot offer incentives.',
            'compensation' => 'Review requests cannot offer compensation.',
            'we will give you' => 'Review requests cannot offer compensation or incentives.',
            'fake review' => 'Review requests cannot generate or solicit fake reviews.',
            'write a review for us' => 'Review requests must ask for honest feedback, not scripted reviews.',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function sensitiveTerms(): array
    {
        return [
            'patient',
            'diagnosis',
            'procedure',
            'treatment details',
            'medication',
            'appointment reason',
            'case',
            'settlement',
            'legal matter',
            'confidential',
            'attorney-client',
            'client file',
        ];
    }
}
