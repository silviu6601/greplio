<?php

namespace App\Constants;

class TenancyPermissionConstants
{
    public const TENANCY_PERMISSION_PREFIX = 'tenancy:';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_USER = 'user';

    public const ROLE_REGIONAL_MANAGER = 'regional manager';

    public const ROLE_LOCATION_MANAGER = 'location manager';

    public const ROLE_STAFF_USER = 'staff user';

    public const ROLE_READ_ONLY_EXECUTIVE = 'read-only executive';

    public const ROLE_COMPLIANCE_REVIEWER = 'compliance reviewer';

    public const TENANT_CREATOR_ROLE = self::ROLE_ADMIN;

    public const PERMISSION_CREATE_SUBSCRIPTIONS = 'tenancy: create subscriptions';

    public const PERMISSION_UPDATE_SUBSCRIPTIONS = 'tenancy: update subscriptions';

    public const PERMISSION_DELETE_SUBSCRIPTIONS = 'tenancy: delete subscriptions';

    public const PERMISSION_VIEW_SUBSCRIPTIONS = 'tenancy: view subscriptions';

    public const PERMISSION_CREATE_ORDERS = 'tenancy: create orders';

    public const PERMISSION_UPDATE_ORDERS = 'tenancy: update orders';

    public const PERMISSION_DELETE_ORDERS = 'tenancy: delete orders';

    public const PERMISSION_VIEW_ORDERS = 'tenancy: view orders';

    public const PERMISSION_VIEW_TRANSACTIONS = 'tenancy: view transactions';

    public const PERMISSION_INVITE_MEMBERS = 'tenancy: invite members';

    public const PERMISSION_MANAGE_TEAM = 'tenancy: manage team';

    public const PERMISSION_UPDATE_TENANT_SETTINGS = 'tenancy: update tenant settings';

    public const PERMISSION_VIEW_ROLES = 'tenancy: view roles';

    public const PERMISSION_CREATE_ROLES = 'tenancy: create roles';

    public const PERMISSION_UPDATE_ROLES = 'tenancy: update roles';

    public const PERMISSION_DELETE_ROLES = 'tenancy: delete roles';

    public const PERMISSION_VIEW_LOCATIONS = 'tenancy: view locations';

    public const PERMISSION_CREATE_LOCATIONS = 'tenancy: create locations';

    public const PERMISSION_UPDATE_LOCATIONS = 'tenancy: update locations';

    public const PERMISSION_DELETE_LOCATIONS = 'tenancy: delete locations';

    public const PERMISSION_MANAGE_LOCATION_IDENTITIES = 'tenancy: manage location identities';

    public const PERMISSION_VIEW_ALL_LOCATIONS = 'tenancy: view all locations';

    public const PERMISSION_MANAGE_LOCATION_ASSIGNMENTS = 'tenancy: manage location assignments';

    public const PERMISSION_VIEW_REVIEWS = 'tenancy: view reviews';

    public const PERMISSION_MANAGE_REVIEWS = 'tenancy: manage reviews';

    public const PERMISSION_MANAGE_REVIEW_SYNCS = 'tenancy: manage review syncs';

    public const PERMISSION_VIEW_REVIEW_REQUESTS = 'tenancy: view review requests';

    public const PERMISSION_MANAGE_REVIEW_REQUESTS = 'tenancy: manage review requests';

    public const PERMISSION_SEND_REVIEW_REQUESTS = 'tenancy: send review requests';

    public const PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS = 'tenancy: manage review request settings';

    /**
     * @return array<int, string>
     */
    public static function allTenantPermissions(): array
    {
        return [
            self::PERMISSION_CREATE_SUBSCRIPTIONS,
            self::PERMISSION_UPDATE_SUBSCRIPTIONS,
            self::PERMISSION_DELETE_SUBSCRIPTIONS,
            self::PERMISSION_VIEW_SUBSCRIPTIONS,
            self::PERMISSION_CREATE_ORDERS,
            self::PERMISSION_UPDATE_ORDERS,
            self::PERMISSION_DELETE_ORDERS,
            self::PERMISSION_VIEW_ORDERS,
            self::PERMISSION_VIEW_TRANSACTIONS,
            self::PERMISSION_INVITE_MEMBERS,
            self::PERMISSION_MANAGE_TEAM,
            self::PERMISSION_UPDATE_TENANT_SETTINGS,
            self::PERMISSION_VIEW_ROLES,
            self::PERMISSION_CREATE_ROLES,
            self::PERMISSION_UPDATE_ROLES,
            self::PERMISSION_DELETE_ROLES,
            self::PERMISSION_VIEW_LOCATIONS,
            self::PERMISSION_CREATE_LOCATIONS,
            self::PERMISSION_UPDATE_LOCATIONS,
            self::PERMISSION_DELETE_LOCATIONS,
            self::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            self::PERMISSION_VIEW_ALL_LOCATIONS,
            self::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
            self::PERMISSION_VIEW_REVIEWS,
            self::PERMISSION_MANAGE_REVIEWS,
            self::PERMISSION_MANAGE_REVIEW_SYNCS,
            self::PERMISSION_VIEW_REVIEW_REQUESTS,
            self::PERMISSION_MANAGE_REVIEW_REQUESTS,
            self::PERMISSION_SEND_REVIEW_REQUESTS,
            self::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function ownerPermissions(): array
    {
        return self::allTenantPermissions();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function defaultTenantRolePermissions(): array
    {
        return [
            self::ROLE_ADMIN => self::ownerPermissions(),
            self::ROLE_REGIONAL_MANAGER => [
                self::PERMISSION_VIEW_LOCATIONS,
                self::PERMISSION_VIEW_REVIEWS,
                self::PERMISSION_MANAGE_REVIEWS,
                self::PERMISSION_VIEW_REVIEW_REQUESTS,
                self::PERMISSION_MANAGE_REVIEW_REQUESTS,
                self::PERMISSION_SEND_REVIEW_REQUESTS,
            ],
            self::ROLE_LOCATION_MANAGER => [
                self::PERMISSION_VIEW_LOCATIONS,
                self::PERMISSION_UPDATE_LOCATIONS,
                self::PERMISSION_MANAGE_LOCATION_IDENTITIES,
                self::PERMISSION_VIEW_REVIEWS,
                self::PERMISSION_MANAGE_REVIEWS,
                self::PERMISSION_VIEW_REVIEW_REQUESTS,
                self::PERMISSION_MANAGE_REVIEW_REQUESTS,
                self::PERMISSION_SEND_REVIEW_REQUESTS,
            ],
            self::ROLE_STAFF_USER => [
                self::PERMISSION_VIEW_LOCATIONS,
                self::PERMISSION_VIEW_REVIEWS,
                self::PERMISSION_VIEW_REVIEW_REQUESTS,
                self::PERMISSION_SEND_REVIEW_REQUESTS,
            ],
            self::ROLE_READ_ONLY_EXECUTIVE => [
                self::PERMISSION_VIEW_LOCATIONS,
                self::PERMISSION_VIEW_ALL_LOCATIONS,
                self::PERMISSION_VIEW_REVIEWS,
                self::PERMISSION_VIEW_REVIEW_REQUESTS,
                self::PERMISSION_VIEW_SUBSCRIPTIONS,
                self::PERMISSION_VIEW_ORDERS,
                self::PERMISSION_VIEW_TRANSACTIONS,
            ],
            self::ROLE_COMPLIANCE_REVIEWER => [
                self::PERMISSION_VIEW_LOCATIONS,
                self::PERMISSION_VIEW_REVIEWS,
                self::PERMISSION_MANAGE_REVIEWS,
                self::PERMISSION_VIEW_REVIEW_REQUESTS,
            ],
            self::ROLE_USER => [],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function ownerRoleNames(): array
    {
        return [
            self::ROLE_ADMIN,
        ];
    }
}
