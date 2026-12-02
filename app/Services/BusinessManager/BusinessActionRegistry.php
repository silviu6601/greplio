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
            'accepted_sources' => ['verified_provider', 'customer_confirmed'],
            'required_capability' => null,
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
            'accepted_sources' => ['verified_provider', 'customer_confirmed'],
            'required_capability' => null,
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
            'accepted_sources' => ['verified_provider', 'customer_confirmed'],
            'required_capability' => null,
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
            'accepted_sources' => ['verified_provider', 'customer_confirmed'],
            'required_capability' => null,
            'risk_level' => 'low',
            'approval_requirement' => 'customer_confirmation',
            'expected_result' => 'Approved business description guidance.',
            'completion_criteria' => ['Customer confirms the factual description'],
            'failure_handling' => ['Never infer a description'],
        ],
        'confirm_primary_phone' => [
            'title' => 'Confirm the primary phone',
            'purpose' => 'Verify the exact public phone number before any identity-sensitive update.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'request_information',
            'accepted_sources' => ['verified_provider', 'customer_confirmed'],
            'required_capability' => null,
            'risk_level' => 'high',
            'approval_requirement' => 'customer_confirmation',
            'expected_result' => 'A customer-confirmed primary phone number.',
            'completion_criteria' => ['Customer supplies the exact public phone number'],
            'failure_handling' => ['Never infer or guess a phone number'],
        ],
        'confirm_website' => [
            'title' => 'Confirm the website',
            'purpose' => 'Verify the exact official website before any identity-sensitive update.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'request_information',
            'accepted_sources' => ['verified_provider', 'customer_confirmed'],
            'required_capability' => null,
            'risk_level' => 'high',
            'approval_requirement' => 'customer_confirmation',
            'expected_result' => 'A customer-confirmed official website URL.',
            'completion_criteria' => ['Customer supplies the exact official website'],
            'failure_handling' => ['Never infer a website'],
        ],
        'confirm_attribute' => [
            'title' => 'Confirm an eligible business attribute',
            'purpose' => 'Resolve one unknown profile attribute with an explicit factual answer.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'request_information',
            'accepted_sources' => ['verified_provider', 'customer_confirmed'],
            'required_capability' => null,
            'risk_level' => 'medium',
            'approval_requirement' => 'customer_confirmation',
            'expected_result' => 'A confirmed answer or a durable unknown state.',
            'completion_criteria' => ['Customer explicitly confirms yes, no or not sure'],
            'failure_handling' => ['Never infer accessibility, payment, amenity or self-identification attributes'],
        ],
        'upload_business_photo' => [
            'title' => 'Add a representative photograph',
            'purpose' => 'Show a real customer-relevant part of the business.',
            'intelligence' => 'visuals',
            'required_facts' => ['business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'request_information',
            'accepted_sources' => ['verified_provider', 'customer_confirmed'],
            'required_capability' => null,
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
            'accepted_sources' => ['verified_provider', 'customer_confirmed', 'public_observation', 'unknown'],
            'required_capability' => null,
            'risk_level' => 'low',
            'approval_requirement' => 'none',
            'expected_result' => 'A person reviews conflicting profile information.',
            'completion_criteria' => ['Conflict sources are compared'],
            'failure_handling' => ['Keep conflicting facts unresolved'],
        ],
        'update_profile_description' => [
            'title' => 'Improve the business description',
            'purpose' => 'Replace an absent or weak description with accurate, customer-approved wording.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['business_description', 'primary_category'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'profile_update',
            'accepted_sources' => ['customer_confirmed', 'verified_provider', 'public_observation'],
            'required_capability' => 'description',
            'risk_level' => 'medium',
            'approval_requirement' => 'specific_customer_authorization',
            'execution_contract' => [
                'endpoint' => 'PATCH /api/v1/misc/google-business/location',
                'field' => 'profile.description',
                'verification' => 'Read the location profile after the update and compare the normalized description.',
            ],
            'expected_result' => 'An accurate Google Business Profile description approved by the customer.',
            'completion_criteria' => ['Customer approves exact proposed text', 'Provider read-back matches the approved text'],
            'failure_handling' => ['Do not retry an ambiguous timeout before reconciliation', 'Do not overwrite a newer Google or customer value'],
        ],
        'update_service_list' => [
            'title' => 'Improve the service list',
            'purpose' => 'Add or correct only customer-confirmed services supported by the location.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['services', 'primary_category'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'profile_update',
            'accepted_sources' => ['customer_confirmed', 'verified_provider'],
            'required_capability' => 'service_list_editable',
            'risk_level' => 'medium',
            'approval_requirement' => 'specific_customer_authorization',
            'execution_contract' => [
                'endpoint' => 'PATCH /api/v1/misc/google-business/location/service-list',
                'field' => 'serviceItems',
                'verification' => 'Read the service list after the update and compare normalized service labels.',
            ],
            'expected_result' => 'A service list containing only verified customer offerings.',
            'completion_criteria' => ['Customer approves the exact services', 'Provider read-back contains the approved services'],
            'failure_handling' => ['Never invent a service or price', 'Stop when provider capability is not confirmed'],
        ],
        'update_primary_category' => [
            'title' => 'Change the primary category',
            'purpose' => 'Align the primary category with the verified core business activity.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['primary_category', 'business_name'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'profile_update',
            'accepted_sources' => ['customer_confirmed', 'verified_provider'],
            'required_capability' => 'primary_category',
            'risk_level' => 'high',
            'approval_requirement' => 'specific_customer_authorization',
            'execution_contract' => [
                'endpoint' => 'PATCH /api/v1/misc/google-business/location',
                'field' => 'categories.primaryCategory.name',
                'requires_category_validation' => true,
                'verification' => 'Read the category after the update and compare the exact Google category resource name.',
            ],
            'expected_result' => 'A provider-validated primary category matching the customer-confirmed core activity.',
            'completion_criteria' => ['Customer approves the exact category', 'Category resource is valid', 'Provider read-back matches'],
            'failure_handling' => ['Never invent a category', 'Treat category changes as high-risk'],
        ],
        'update_regular_hours' => [
            'title' => 'Correct regular opening hours',
            'purpose' => 'Replace missing or conflicting regular hours with customer-confirmed structured hours.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['opening_hours'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'profile_update',
            'accepted_sources' => ['customer_confirmed', 'verified_provider', 'public_observation'],
            'required_capability' => 'regular_hours',
            'risk_level' => 'medium',
            'approval_requirement' => 'specific_customer_authorization',
            'execution_contract' => [
                'endpoint' => 'PATCH /api/v1/misc/google-business/location/hours',
                'field' => 'regularHours',
                'verification' => 'Read regular hours after the update and compare normalized periods.',
            ],
            'expected_result' => 'Accurate regular opening hours on the Google profile.',
            'completion_criteria' => ['Customer approves exact hours', 'Provider read-back matches'],
            'failure_handling' => ['Never guess hours', 'Do not modify special hours without separate approval'],
        ],
        'update_primary_phone' => [
            'title' => 'Update the primary phone',
            'purpose' => 'Correct an identity-sensitive primary phone using verified information.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['primary_phone'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'profile_update',
            'accepted_sources' => ['customer_confirmed', 'verified_provider'],
            'required_capability' => 'primary_phone',
            'risk_level' => 'high',
            'approval_requirement' => 'specific_customer_authorization',
            'execution_contract' => [
                'endpoint' => 'PATCH /api/v1/misc/google-business/location',
                'field' => 'phoneNumbers.primaryPhone',
                'verification' => 'Read the phone number after the update and compare normalized digits.',
            ],
            'expected_result' => 'A verified primary phone number.',
            'completion_criteria' => ['Customer confirms exact number', 'Provider read-back matches'],
            'failure_handling' => ['Treat phone changes as high-risk identity changes'],
        ],
        'update_website' => [
            'title' => 'Update the website',
            'purpose' => 'Add or correct the official business website.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['website'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'profile_update',
            'accepted_sources' => ['customer_confirmed', 'verified_provider', 'public_observation'],
            'required_capability' => 'website',
            'risk_level' => 'high',
            'approval_requirement' => 'specific_customer_authorization',
            'execution_contract' => [
                'endpoint' => 'PATCH /api/v1/misc/google-business/location',
                'field' => 'websiteUri',
                'verification' => 'Read the website after the update and compare the normalized URL.',
            ],
            'expected_result' => 'The official website URL on the Google profile.',
            'completion_criteria' => ['Customer confirms exact URL', 'Provider read-back matches'],
            'failure_handling' => ['Do not infer a website', 'Treat website changes as high-risk identity changes'],
        ],
        'update_verified_attribute' => [
            'title' => 'Set a verified business attribute',
            'purpose' => 'Set an applicable attribute only when the customer or provider has verified the fact.',
            'intelligence' => 'profile_optimisation',
            'required_facts' => ['primary_category'],
            'required_permission' => 'manage_location',
            'allowed_operation' => 'profile_update',
            'accepted_sources' => ['customer_confirmed', 'verified_provider'],
            'required_capability' => 'available_attributes',
            'risk_level' => 'medium',
            'approval_requirement' => 'specific_customer_authorization',
            'execution_contract' => [
                'endpoint' => 'PATCH /api/v1/misc/google-business/location/attributes',
                'field' => 'attributes',
                'requires_available_attribute' => true,
                'verification' => 'Read current attributes after the update and compare the exact attribute and value.',
            ],
            'expected_result' => 'A verified attribute correctly represented on the profile.',
            'completion_criteria' => ['Attribute exists in available attributes', 'Customer approves', 'Provider read-back matches'],
            'failure_handling' => ['Never infer accessibility or ownership attributes'],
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
