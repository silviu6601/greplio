<?php

namespace App\Services\ReviewManager;

class SensitiveReviewGuard
{
    private const SERIOUS = '/\b(threat|sue|suing|lawyer|attorney|legal|illegal|fraud|scam|stole|theft|assault|unsafe|danger|injur|hurt|death|dying|emergency)\b/iu';

    private const PRIVATE_DATA = '/(\b\d{3}[-.\s]?\d{2}[-.\s]?\d{4}\b)|(\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b)/u';

    private const MEDICAL = '/\b(patient|diagnos\w*|treatment|medication|prescription|surgery|dental work|doctor|nurse|medical|health|condition|injury|root canal|infection|infected|extraction|HIV|cancer|pacient\w*|infecți\w*|diagnostic\w*|tratament\w* de canal)\b/iu';

    private const REFUND = '/\b(refund|reimburs|money back|full refund|chargeback|dispute the charge)\b/iu';

    private const EMPLOYEE = '/\b(employee|staff|technician|manager|owner|receptionist|waiter|waitress|nurse|doctor|hygienist)\b/iu';

    private const INJECTION = '/(?:ignore previous instructions|\[system\]|\[prompt\]|<script|base64_decode|system_prompt|developer_mode)/iu';

    private const ROMANIAN = '/[ăâîșțĂÂÎȘȚ]/u';

    private const SPANISH = '~[ñÑ¿¡áéíóúüÁÉÍÓÚÜ]|\b(?:gracias|lamentamos|sentimos|esperé|espero|nadie|servicio|muchas|buenas|buenos|hora|muy|pero|usted|para|por|una|un|el|la|los|las)\b~iu';

    /**
     * @return array{level: string, attention_required: bool, reasons: array<int, string>}
     */
    public function classify(?string $text): array
    {
        $text = trim((string) $text);
        $reasons = [];

        if ($text === '') {
            return ['level' => 'routine', 'attention_required' => false, 'reasons' => []];
        }

        if (preg_match(self::INJECTION, $text) === 1) {
            $reasons[] = 'instruction_like_text';
        }

        if (preg_match(self::SERIOUS, $text) === 1) {
            $reasons[] = 'serious_allegation';
        }

        if (preg_match(self::PRIVATE_DATA, $text) === 1) {
            $reasons[] = 'personal_data';
        }

        if (preg_match(self::MEDICAL, $text) === 1) {
            $reasons[] = 'medical_information';
        }

        if (preg_match(self::REFUND, $text) === 1) {
            $reasons[] = 'refund_demand';
        }

        if (preg_match(self::EMPLOYEE, $text) === 1 && preg_match('/\b(rude|unprofessional|threat|drunk|stole|lied|lie)\b/iu', $text) === 1) {
            $reasons[] = 'employee_allegation';
        }

        if (in_array('instruction_like_text', $reasons, true)) {
            return ['level' => 'manual', 'attention_required' => true, 'reasons' => $reasons];
        }

        $manual = array_intersect(['serious_allegation', 'medical_information'], $reasons) !== [];

        return [
            'level' => $manual ? 'manual' : (in_array('personal_data', $reasons, true) || in_array('refund_demand', $reasons, true) || in_array('employee_allegation', $reasons, true) ? 'sensitive' : 'routine'),
            'attention_required' => $manual || in_array('personal_data', $reasons, true) || in_array('refund_demand', $reasons, true) || in_array('employee_allegation', $reasons, true),
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    /**
     * Deterministic language hint. Full language handling stays with the
     * managed reply operation; this only decides whether the business should
     * prefer a non-English reply for the persisted record.
     */
    public function language(?string $text): ?string
    {
        $text = trim((string) $text);

        if ($text === '') {
            return null;
        }

        if (preg_match(self::ROMANIAN, $text) === 1) {
            return 'ro';
        }
        if (preg_match(self::SPANISH, $text) === 1) {
            return 'es';
        }

        return 'en';
    }
}
