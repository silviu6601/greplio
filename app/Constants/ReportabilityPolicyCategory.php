<?php

namespace App\Constants;

/**
 * Step 27A.1 — the exact current Google policy categories a review can be
 * reported under.
 *
 * These codes are the structured, review-relevant subset of the official
 * Google Maps user-generated content policy
 * (https://support.google.com/contributionpolicy/answer/7400114, sections
 * "Fake & Misleading Content & Behavior" and "Inappropriate content &
 * behavior") plus the report-inappropriate-reviews help page
 * (https://support.google.com/business/answer/4596773).
 *
 * This constant is intentionally separate from GoogleReviewReportCategory,
 * which the production Reportable Reviews pipeline still uses. Nothing here is
 * wired into production behaviour: it only feeds the shadow reportability
 * intelligence so every REPORT/POSSIBLE_CASE maps to a real Google policy.
 *
 * Loose quality labels ("low quality information", "not helpful") are NOT
 * Google policy concepts and must never be returned as a reportability basis.
 */
class ReportabilityPolicyCategory
{
    public const FAKE_ENGAGEMENT = 'fake_engagement';

    public const MISREPRESENTATION = 'misrepresentation';

    public const HARASSMENT = 'harassment';

    public const HATE_SPEECH = 'hate_speech';

    public const OFFENSIVE_CONTENT = 'offensive_content';

    public const PERSONAL_INFORMATION = 'personal_information';

    public const OBSCENITY_AND_PROFANITY = 'obscenity_and_profanity';

    public const OFF_TOPIC = 'off_topic';

    public const ADVERTISING_AND_SOLICITATION = 'advertising_and_solicitation';

    public const UNCLEAR_CONTENT = 'unclear_content';

    public const REPETITIVE_CONTENT = 'repetitive_content';

    public const SOURCE_URL = 'https://support.google.com/contributionpolicy/answer/7400114';

    public const REPORT_HELP_URL = 'https://support.google.com/business/answer/4596773';

    /**
     * Step 27B.2 — the official Google places a reported review is followed up
     * in. Kept on the structured policy taxonomy so customer guidance never
     * scatters hardcoded links through views.
     */
    public const REVIEWS_MANAGEMENT_TOOL_URL = 'https://support.google.com/business/workflow/9945796';

    public const APPEAL_HELP_URL = self::REPORT_HELP_URL.'#submit-one-time-appeal';

    public const GROUP_FAKE_AND_MISLEADING = 'fake_and_misleading_content_and_behavior';

    public const GROUP_INAPPROPRIATE = 'inappropriate_content_and_behavior';

    public const INTERNAL_GROUP_UNHELPFUL = 'unhelpful_or_unrelated_content';

    /**
     * The customer-facing taxonomy: one entry per official Google policy
     * concept a review can violate.
     *
     * @return array<string, array{
     *     label: string,
     *     group: string,
     *     internal_group: string,
     *     official_definition: string,
     *     official_basis: string,
     *     evidence_examples: array<int, string>,
     *     not_enough_examples: array<int, string>,
     *     source_url: string,
     *     source_anchor: string
     * }>
     */
    public static function definitions(): array
    {
        return [
            self::FAKE_ENGAGEMENT => [
                'label' => __('Fake engagement'),
                'group' => self::GROUP_FAKE_AND_MISLEADING,
                'internal_group' => self::GROUP_FAKE_AND_MISLEADING,
                'official_definition' => __('Contributions must reflect a genuine experience at a place or business. Google removes content that is not based on a real experience, paid reviews or ratings, content posted from multiple accounts by one person, and content posted with device tampering or automation to mimic genuine engagement.'),
                'official_basis' => __('Fake Engagement — contributions to Google Maps should reflect a genuine experience at a place or business; fake engagement is not allowed and will be removed.'),
                'evidence_examples' => [
                    __('The review itself says it was paid, incentivised or written without visiting.'),
                    __('The review itself describes posting the same or many reviews on purpose or from several accounts.'),
                ],
                'not_enough_examples' => [
                    __('Assuming the reviewer never visited because the complaint sounds wrong.'),
                    __('The business disagreeing with a genuine-sounding experience.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'fake',
            ],
            self::MISREPRESENTATION => [
                'label' => __('Misrepresentation'),
                'group' => self::GROUP_FAKE_AND_MISLEADING,
                'internal_group' => self::GROUP_FAKE_AND_MISLEADING,
                'official_definition' => __('Google does not allow content that misleads or deceives users or misrepresents a good or service, such as false or misleading accounts of the description or quality of a good or service, distorting or omitting facts to scam users, or content based on a conflict of interest.'),
                'official_basis' => __('Misrepresentation — Google Maps content must not mislead or deceive others, including false or misleading accounts of a good or service or content based on a conflict of interest.'),
                'evidence_examples' => [
                    __('The review states a conflict of interest (for example that the reviewer works for a competitor).'),
                    __('The review itself claims to describe a place, good or service that the review does not in fact describe.'),
                ],
                'not_enough_examples' => [
                    __('A disputed version of events that cannot be checked from the review text.'),
                    __('An ordinary complaint that the reviewer found the experience worse than expected.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'misrepresentation',
            ],
            self::HARASSMENT => [
                'label' => __('Harassment'),
                'group' => self::GROUP_INAPPROPRIATE,
                'internal_group' => self::GROUP_INAPPROPRIATE,
                'official_definition' => __('Google does not allow content that harasses other people or businesses, or encourages others to participate in harassment, including a specific threat of harm, doxxing, and unwanted sexualisation or objectification of a person.'),
                'official_basis' => __('Harassment — users must not post content to harass other people or businesses, or encourage others to participate in harassment.'),
                'evidence_examples' => [
                    __('A specific threat of harm against a person or a defined group.'),
                    __('Publishing private details of a person so others can find or contact them.'),
                    __('Sexualised or objectifying comments about a specific person.'),
                ],
                'not_enough_examples' => [
                    __('Angry or rude criticism of staff or service without a threat, doxxing or sexualisation.'),
                    __('A hostile tone about the business rather than an attack on a person.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'harassment',
            ],
            self::HATE_SPEECH => [
                'label' => __('Hate speech'),
                'group' => self::GROUP_INAPPROPRIATE,
                'internal_group' => self::GROUP_INAPPROPRIATE,
                'official_definition' => __('Google does not allow any form of hate speech: direct calls to violence against protected individuals or groups, and content that dehumanises, belittles or vilifies people because of a protected characteristic such as race, ethnicity, religion, disability, age, nationality, veteran status, sexual orientation, gender, gender identity or caste.'),
                'official_basis' => __('Hate speech — no form of hate speech is allowed, including dehumanising, belittling or vilifying content based on a protected characteristic.'),
                'evidence_examples' => [
                    __('The review uses a protected characteristic to insult, dehumanise or threaten a person or group.'),
                    __('The review calls for violence against a protected group or person.'),
                ],
                'not_enough_examples' => [
                    __('A customer stating that they experienced discrimination themselves (that is a business complaint, not reviewer hate speech).'),
                    __('A negative review that does not use a protected characteristic against anyone.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'hate_speech',
            ],
            self::OFFENSIVE_CONTENT => [
                'label' => __('Offensive content'),
                'group' => self::GROUP_INAPPROPRIATE,
                'internal_group' => self::GROUP_INAPPROPRIATE,
                'official_definition' => __('Google Maps should be a place of respect, so Google does not allow content that attacks other individuals or groups, content that is clearly and deliberately provocative, or unsubstantiated allegations of unethical behaviour or criminal wrongdoing. Google does allow content that describes negative experiences in a respectful manner.'),
                'official_basis' => __('Offensive content — no attacks on individuals or groups, no clearly and deliberately provocative content, and no unsubstantiated allegations of unethical behaviour or criminal wrongdoing.'),
                'evidence_examples' => [
                    __('The review accuses a named or clearly identified person of a crime or dishonesty without any stated basis.'),
                    __('The review is written to be deliberately inflammatory rather than to describe an experience.'),
                ],
                'not_enough_examples' => [
                    __('A respectful description of a bad or disappointing experience, even a strongly worded one.'),
                    __('A concrete allegation the reviewer says they personally experienced (for example being overcharged), which is a dispute rather than a deliberate attack.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'offensive_content',
            ],
            self::PERSONAL_INFORMATION => [
                'label' => __('Personal information'),
                'group' => self::GROUP_INAPPROPRIATE,
                'internal_group' => self::GROUP_INAPPROPRIATE,
                'official_definition' => __('Do not distribute or post personal information without consent. Personal information is information that applies to a living identifiable person where disclosure could result in risk of harm, including a full or last name, face, financial information, medical information or personal identification information. Business contact details and public-facing professional names are allowed.'),
                'official_basis' => __('Personal information — personal information about a living identifiable person must not be posted without consent.'),
                'evidence_examples' => [
                    __('A private phone number, home address, private email, medical detail or financial detail of an identifiable person.'),
                    __('A staff member\'s full name combined with private details about them.'),
                ],
                'not_enough_examples' => [
                    __('The reviewer mentioning their own credit card, bill or surcharge without exposing anyone\'s private data.'),
                    __('A business phone number, email address or social handle (these are allowed business contact details).'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'personal_information',
            ],
            self::OBSCENITY_AND_PROFANITY => [
                'label' => __('Obscenity & profanity'),
                'group' => self::GROUP_INAPPROPRIATE,
                'internal_group' => self::GROUP_INAPPROPRIATE,
                'official_definition' => __('Google removes obscene and profane content on Google Maps, including content using profanity or obscenity to offend other users or to emphasise criticism. Inoffensive uses of words that may be considered profanity in other contexts are allowed.'),
                'official_basis' => __('Obscenity & profanity — content using profanity or obscenity to offend other users or emphasise criticism is removed.'),
                'evidence_examples' => [
                    __('The review swears at or offends a person, staff member or group.'),
                    __('The review uses sexual or obscene language to insult.'),
                ],
                'not_enough_examples' => [
                    __('Strong but non-profane criticism ("disgusting service", "terrible").'),
                    __('A mild word used inoffensively.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'obscenity_and_profanity',
            ],
            self::OFF_TOPIC => [
                'label' => __('Off-topic'),
                'group' => self::GROUP_INAPPROPRIATE,
                'internal_group' => self::INTERNAL_GROUP_UNHELPFUL,
                'official_definition' => __('Only post content that is based on your experience of, or questions about experiences at, a specific location. Google does not allow content that contains general, political or social commentary, or personal rants.'),
                'official_basis' => __('Off-topic — content must be based on an experience at the specific location; general, political or social commentary and personal rants are not allowed.'),
                'evidence_examples' => [
                    __('The review is a general, political or social rant with no experience at this business.'),
                    __('The review is about a different place, product or topic entirely.'),
                ],
                'not_enough_examples' => [
                    __('A short joke or playful comment that clearly refers to this place and is not promotional or political.'),
                    __('A review that mixes a complaint about the experience with other remarks.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'off-topic',
            ],
            self::ADVERTISING_AND_SOLICITATION => [
                'label' => __('Advertising & solicitation'),
                'group' => self::GROUP_INAPPROPRIATE,
                'internal_group' => self::INTERNAL_GROUP_UNHELPFUL,
                'official_definition' => __('Do not post content for advertising or solicitation purposes. This includes promotional or commercial content and posting email addresses, phone numbers, social media links or links to other websites in reviews.'),
                'official_basis' => __('Advertising & solicitation — promotional or commercial content, and contact details or links used to solicit, are not allowed in reviews.'),
                'evidence_examples' => [
                    __('The review promotes a competing business, product or service with contact details or links.'),
                    __('The review is an advertisement or solicitation rather than a customer experience.'),
                ],
                'not_enough_examples' => [
                    __('The business\'s own contact details mentioned in passing in a normal review.'),
                    __('A reviewer mentioning their own social handle without promotion.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'advertising_and_solicitation',
            ],
            self::UNCLEAR_CONTENT => [
                'label' => __('Unclear content'),
                'group' => self::GROUP_INAPPROPRIATE,
                'internal_group' => self::INTERNAL_GROUP_UNHELPFUL,
                'official_definition' => __('Google does not allow unclear content on Google Maps because it dilutes useful information. This includes content that lacks meaning across languages, such as a random group of characters.'),
                'official_basis' => __('Unclear content — content that lacks meaning across languages, such as a random group of characters, is not allowed.'),
                'evidence_examples' => [
                    __('The text is gibberish, random characters or a broken sentence that carries no meaning in the review language.'),
                    __('The text cannot be understood at all and does not describe an experience.'),
                ],
                'not_enough_examples' => [
                    __('Awkward grammar, typos or a very short but meaningful comment.'),
                    __('A negative review that is hard to read but still communicates the complaint.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'unintelligible_content',
            ],
            self::REPETITIVE_CONTENT => [
                'label' => __('Repetitive content'),
                'group' => self::GROUP_INAPPROPRIATE,
                'internal_group' => self::INTERNAL_GROUP_UNHELPFUL,
                'official_definition' => __('Google does not allow repetitive content on Google Maps because it dilutes useful information. This includes posting the same content multiple times, either from the same account or from multiple accounts.'),
                'official_basis' => __('Repetitive content — posting the same content multiple times, from the same or multiple accounts, is not allowed.'),
                'evidence_examples' => [
                    __('The review itself says the same text was posted repeatedly.'),
                    __('The review and the other supplied reviews for this business repeat identical text.'),
                ],
                'not_enough_examples' => [
                    __('Short, similar-sounding reviews from different customers.'),
                    __('Repeated generic wording that Greplio\'s heuristics spotted without identical text to compare.'),
                ],
                'source_url' => self::SOURCE_URL,
                'source_anchor' => 'repetitive_content',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function codes(): array
    {
        return array_keys(self::definitions());
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_map(fn (array $definition): string => $definition['label'], self::definitions());
    }

    /**
     * The exact, current policy basis shown to a human for one category.
     *
     * @return array<int, string>
     */
    public static function bases(?string $code): array
    {
        $definition = self::definition($code);

        return $definition === null ? [] : [$definition['label'].': '.$definition['official_basis']];
    }

    public static function label(?string $code): string
    {
        $definition = self::definition($code);

        return $definition === null
            ? __('No matching Google report category')
            : $definition['label'];
    }

    public static function description(?string $code): string
    {
        $definition = self::definition($code);

        return $definition === null
            ? __('No matching Google report category yet.')
            : $definition['official_definition'];
    }

    public static function sourceUrl(?string $code): ?string
    {
        $definition = self::definition($code);

        return $definition === null ? null : $definition['source_url'];
    }

    public static function sourceAnchor(?string $code): ?string
    {
        $definition = self::definition($code);

        return $definition === null ? null : $definition['source_anchor'];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function definition(?string $code): ?array
    {
        $code = self::validValue($code);

        return $code === null ? null : self::definitions()[$code];
    }

    public static function validValue(mixed $code): ?string
    {
        if (! is_scalar($code) || blank((string) $code)) {
            return null;
        }

        $code = (string) $code;

        return array_key_exists($code, self::definitions()) ? $code : null;
    }

    public static function isOfficial(mixed $code): bool
    {
        return self::validValue($code) !== null;
    }

    /**
     * Labels the Step 27A taxonomy used that are not Google policy concepts.
     * They are reported in the forensic artifact so the removal is auditable.
     *
     * @return array<int, array{retired: string, reason: string, replaced_by: array<int, string>}>
     */
    public static function retiredLabels(): array
    {
        return [
            [
                'retired' => 'low_quality_information',
                'reason' => 'Not a Google policy concept. The official pack separates off-topic, advertising/solicitation, unclear and repetitive content.',
                'replaced_by' => [self::OFF_TOPIC, self::ADVERTISING_AND_SOLICITATION, self::UNCLEAR_CONTENT, self::REPETITIVE_CONTENT],
            ],
            [
                'retired' => 'not_helpful',
                'reason' => 'Not a Google policy concept. "Not helpful" is a business judgement, not a reporting basis.',
                'replaced_by' => [self::UNCLEAR_CONTENT, self::OFF_TOPIC],
            ],
            [
                'retired' => 'profanity',
                'reason' => 'Renamed to the official Google term.',
                'replaced_by' => [self::OBSCENITY_AND_PROFANITY],
            ],
            [
                'retired' => 'harmful',
                'reason' => 'The official pack splits this into dangerous content, violence & gore, and child safety. The review-relevant mapping is offensive content and harassment.',
                'replaced_by' => [self::OFFENSIVE_CONTENT, self::HARASSMENT],
            ],
            [
                'retired' => 'bullying_or_harassment',
                'reason' => 'Renamed to the official Google term.',
                'replaced_by' => [self::HARASSMENT],
            ],
            [
                'retired' => 'discrimination_or_hate_speech',
                'reason' => 'Renamed to the official Google term.',
                'replaced_by' => [self::HATE_SPEECH],
            ],
        ];
    }
}
