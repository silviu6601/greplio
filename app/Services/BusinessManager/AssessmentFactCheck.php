<?php

namespace App\Services\BusinessManager;

use App\Services\BusinessTwin\BusinessIntelligenceContext;

/**
 * A response matching the schema can still be untrue. Statements that contradict the
 * stored evidence are removed before anything is shown or acted on.
 */
class AssessmentFactCheck
{
    private const MISSING = '(?:unknown|missing|absent|not (?:known|provided|available|listed|set|supplied|recorded|configured|added)|is needed|needs to be added)';

    /** @var array<int, string> */
    private array $rejected = [];

    /**
     * @param  array<string, mixed>  $context  from BusinessIntelligenceContext::build()
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    public function apply(array $context, array $output): array
    {
        $this->rejected = [];

        foreach (['summary', 'business_understanding'] as $key) {
            $sentences = preg_split('/(?<=[.!?])\s+/', trim((string) ($output[$key] ?? ''))) ?: [];
            $output[$key] = implode(' ', array_filter($sentences, fn (string $sentence): bool => $this->accept($context, $sentence)));
        }
        $output['working_signals'] = array_values(array_filter((array) ($output['working_signals'] ?? []), fn (mixed $row): bool => $this->accept($context, (string) $row)));

        foreach (['attention_items' => ['title', 'reason'], 'opportunities' => ['title', 'why_it_matters']] as $list => $fields) {
            $output[$list] = array_values(array_filter(
                (array) ($output[$list] ?? []),
                fn (mixed $row): bool => is_array($row) && collect($fields)->every(fn (string $field): bool => $this->accept($context, (string) ($row[$field] ?? ''))),
            ));
        }
        $output['rejected_statements'] = array_values(array_unique($this->rejected));

        return $output;
    }

    /** @param  array<string, mixed>  $context */
    public function contradicts(array $context, string $text): ?string
    {
        foreach (preg_split('/(?<=[.!?;])\s+/', $text) ?: [] as $sentence) {
            $known = [
                'phone' => [data_get($context, 'contact.phone'), '(?:tele)?phone(?: number)?'],
                'website' => [data_get($context, 'contact.website'), 'website'],
                'description' => [data_get($context, 'business_information.description'), 'description'],
                'address' => [data_get($context, 'business_information.address'), 'address'],
                'opening_hours' => [data_get($context, 'operations.regular_hours'), '(?:opening |regular )?hours'],
            ];

            foreach ($known as $field => [$value, $word]) {
                // "phone ... unknown" and "no phone", but not "no description, although the phone is set".
                if (filled($value) && preg_match('/\b'.$word.'\b(?:(?!\b(?:description|website|phone|address|hours|services)\b)[^.,;]){0,40}\b'.self::MISSING.'\b|\b(?:no|missing|unknown|add an?|without an?) (?:primary |business )?'.$word.'\b/i', $sentence)
                    && ! ($field === 'website' && preg_match('/placeholder|booking/i', $sentence))) {
                    return "known_{$field}_reported_missing";
                }
            }
            foreach ((array) (data_get($context, 'services.declined_terms') ?? data_get($context, 'services.owner_declined', [])) as $name) {
                // It may be mentioned to say it is not offered or should be removed, never to market it.
                if (app(BusinessIntelligenceContext::class)->mentionsAny($sentence, [$name])
                    && preg_match('/\b(?:not offered|no longer|(?:do|does)(?: not|n\'t) (?:offer|provide|advertise|promote)|not (?:a )?service|remove|delete|declined|wrong|incorrect)\b/i', $sentence) !== 1) {
                    return 'declined_service_promoted';
                }
            }
            $configured = data_get($context, 'services.configured');
            $confirmed = (array) data_get($context, 'services.owner_confirmed', []);

            if ($configured === [] && $confirmed === []) {
                // A suggestion may be asked about, never stated as an offering.
                $hedged = preg_match('/suggest|categor|confirm|whether|\bif\b|\?|such as|for example|e\.g\.|\bdo you\b|which|\bnone\b|\bno\b|\bnot\b|\bzero\b|\b0\b|add /i', $sentence) === 1;

                if (! $hedged && preg_match('/\b(?:only|one|1|single|two|three|\d+)\b[^.]{0,30}\bservices?\b|\bservices?\b[^.]{0,20}\b(?:listed|configured|set)\b/i', $sentence)) {
                    return 'services_counted_but_none_configured';
                }

                foreach ((array) data_get($context, 'services.unconfirmed_candidates', []) as $name) {
                    if (! $hedged && mb_stripos($sentence, $name) !== false && preg_match('/\b(?:offers?|offered|provides?|lists?|listed|configured|specializ)/i', $sentence)) {
                        return 'suggested_service_stated_as_offered';
                    }
                }
            } elseif (preg_match('/\bno (?:configured |listed )?services?\b|\bservices? (?:are|is) (?:unknown|missing)\b/i', $sentence)) {
                return 'configured_services_reported_missing';
            }

            if (data_get($context, 'reputation.public_review_total') === null
                && preg_match('/\b(?:no|zero|0) (?:customer |google |public )?reviews\b|\b(?:has not|hasn\'t|not yet) (?:received|got|collected) (?:any )?reviews\b|\bwithout (?:any )?reviews\b/i', $sentence)) {
                return 'unknown_review_total_reported_as_zero';
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $context */
    private function accept(array $context, string $text): bool
    {
        $reason = $this->contradicts($context, $text);

        if ($reason === null) {
            return true;
        }
        $this->rejected[] = $reason;

        return false;
    }
}
