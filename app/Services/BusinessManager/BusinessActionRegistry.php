<?php

namespace App\Services\BusinessManager;

use InvalidArgumentException;

class BusinessActionRegistry
{
    /** @var array<string, array<string, mixed>> */
    private const ACTIONS = [
        'confirm_primary_category' => [
            'title' => 'Confirm the primary category',
            'purpose' => 'Make sure the profile category matches the main service the business wants to be found for.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'request_information',
            'risk_level' => 'low',
            'approval_requirement' => 'customer_confirmation',
            'expected_result' => 'A verified primary Google Business Profile category.',
            'completion_criteria' => ['Customer confirms the category', 'Later profile execution remains separately authorized'],
            'failure_handling' => ['Keep the action pending', 'Do not infer a category'],
        ],
        'confirm_services' => [
            'title' => 'Confirm important services',
            'purpose' => 'Identify the services customers should see on the Google profile.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'request_information',
            'risk_level' => 'low',
            'approval_requirement' => 'customer_confirmation',
            'expected_result' => 'A verified list of services for future profile work.',
            'completion_criteria' => ['Customer confirms the service list'],
            'failure_handling' => ['Never invent services', 'Leave the request pending'],
        ],
        'confirm_opening_hours' => [
            'title' => 'Confirm opening hours',
            'purpose' => 'Keep public opening hours accurate.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'request_information',
            'risk_level' => 'medium',
            'approval_requirement' => 'customer_confirmation',
            'expected_result' => 'Verified regular and holiday opening hours.',
            'completion_criteria' => ['Customer confirms opening hours'],
            'failure_handling' => ['Retain the previous verified hours', 'Mark the request expired for a person to review'],
        ],
        'confirm_business_description' => [
            'title' => 'Confirm a useful business description',
            'purpose' => 'Explain clearly what the business does and who it helps.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'request_information',
            'risk_level' => 'low',
            'approval_requirement' => 'customer_confirmation',
            'expected_result' => 'Approved business description guidance.',
            'completion_criteria' => ['Customer confirms the factual description'],
            'failure_handling' => ['Never infer a description'],
        ],
        'upload_business_photo' => [
            'title' => 'Add a representative photograph',
            'purpose' => 'Show a real customer-relevant part of the business.',
            'intelligence' => 'visuals',
            'required_facts' => ['business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'request_information',
            'risk_level' => 'low',
            'approval_requirement' => 'customer_upload',
            'expected_result' => 'An authorized real business photograph.',
            'completion_criteria' => ['Customer supplies a photograph they are authorized to use'],
            'failure_handling' => ['Never substitute an AI-generated image for the real business'],
        ],
        'review_profile_consistency' => [
            'title' => 'Review profile consistency',
            'purpose' => 'Check verified information for conflicting or stale details.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['business_name'],
            'required_permission' => 'view_location',
            'allowed_operation' => 'internal_review',
            'risk_level' => 'low',
            'approval_requirement' => 'none',
            'expected_result' => 'A person reviews conflicting profile information.',
            'completion_criteria' => ['Conflict sources are compared'],
            'failure_handling' => ['Keep conflicting facts unresolved'],
        ],
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        return self::ACTIONS;
    }

    /**
     * @return array<int, string>
     */
    public function keys(): array
    {
        return array_keys(self::ACTIONS);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $key): array
    {
        if (! isset(self::ACTIONS[$key])) {
            throw new InvalidArgumentException("Unknown Business AI Manager action [{$key}].");
        }

        return ['key' => $key] + self::ACTIONS[$key];
    }
}
