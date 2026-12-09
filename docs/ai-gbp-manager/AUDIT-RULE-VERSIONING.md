# Audit rule versioning and rollback

Date: 2026-12-09.

## Principle

Deterministic audit rules are typed, validated, data-only definitions. The
catalogue is versioned independently of the capability registry and the AI
prompts, so a threshold, severity, wording or applicability change can be
reviewed and rolled back without touching underlying capability or model
configuration.

## Version identifier

The catalogue version is `profile_audit.rules_version` in
`config/profile_audit.php`, currently `2026.12.09.1`. Every rule carries the
same catalogue version in its `version` field, plus its own stable `id`,
`previous_version` and `research_review_date`.

## Runtime overrides

Rule definitions are safe PHP seed defaults. Admin-approved overrides are stored
in `storage/app/private/audit-rule-overrides.json` via
`DeterministicRuleOverrides` and merged over the seed at runtime. The supported
overridable properties are: `active`, `threshold`, `severity`,
`classification`, `customer_message`, `action_key`,
`requires_owner_approval`, `applicable_conditions`, `required_states` and
`min_completeness`.

An approved threshold change is activated and rolled back without editing PHP
through `php artisan greplio:audit-rule-override`:

```
php artisan greplio:audit-rule-override posts_latest_older_than_threshold --threshold=14
php artisan greplio:audit-rule-override posts_latest_older_than_threshold --rollback
```

This is covered by `DeterministicAuditEvaluatorTest::test_threshold_override_activates_and_rolls_back_without_php_edit`.

## Rule definition shape

Every rule carries at minimum:

- stable `id`;
- `version` (catalogue version);
- `feature_key`;
- human-readable `description`;
- `evidence_paths` (what evidence the rule depends on);
- bounded `evaluator` and its `operator`/`threshold`/`within` parameters;
- `classification` and `severity`;
- `source_references` and `research_review_date`;
- customer-facing `customer_message`;
- `action_key` and `requires_owner_approval`;
- `active` and `previous_version`.

## Safety boundary

Rule definitions never contain executable PHP, JavaScript, SQL or
AI-generated code. Only the bounded evaluators implemented in
`DeterministicAuditEvaluator` may run. Adding a new evaluator is a normal code
change with code review and deployment; it is never a stored string that could
be interpreted at runtime.

## Lifecycle

1. DeepSeek Flash proposes a rule change (new rule, revised threshold, revised
   applicability, deprecation, better wording, or a new evidence opportunity).
2. The proposal cites the existing rule, the proposed change, supporting
   sources, rationale, expected impact, known limitations and evaluation
   requirements.
3. The proposal is not auto-activated. It is replayed against retained
   benchmark evidence first.
4. An admin reviews, approves, versions and activates the change through the
   Admin AI Brain (or the override command for bounded threshold/wording
   changes).
5. The previous version is retained in `previous_version` for rollback.

## Invalidation

Changing `profile_audit.rules_version` invalidates cached deterministic rule
evaluations and forces any AI interpretation of those findings to refresh.
Historical audit snapshots record the rule version that produced them and are
never silently rewritten under new rules.

## Re-evaluation without new provider calls

Replaying an approved rule version against retained evidence must not trigger
new paid provider requests when retained evidence is sufficient. Fresh provider
retrieval is reserved for genuinely new evidence needs.
