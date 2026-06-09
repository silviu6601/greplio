<?php

namespace App\Constants;

class TenancyPermissionConstants
{
    public const TENANCY_PERMISSION_PREFIX = 'tenancy:';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_USER = 'user';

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
}
