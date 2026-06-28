<?php

namespace Tests\Feature;

class GreplioTenantRolesAccessDocsTest extends FeatureTest
{
    public function test_tenant_roles_access_doc_covers_expected_operational_distinctions(): void
    {
        $path = base_path('docs/greplio-tenant-roles-and-access.md');

        $this->assertFileExists($path);

        $doc = file_get_contents($path);

        foreach ([
            'SaaSykit app admin access is controlled by the user `is_admin` flag',
            'customer dashboard access is tenant-scoped',
            'does not need to be an app admin',
            'Owner / HQ Admin',
            'Google review monitoring',
            'AI review reply drafts',
            'risky review alerts',
            'QR review assets',
            'reply style settings',
            'php artisan greplio:tenant-access-audit --email=tomtoe6600@gmail.com',
            'php artisan greplio:repair-tenant-owner-access --email=tomtoe6600@gmail.com --execute',
            'Incomplete Greplio onboarding should show setup paths or empty states',
            'Non-owner users remain scoped to assigned locations',
            'Subscription seat/user count does not control Greplio feature visibility',
        ] as $expected) {
            $this->assertStringContainsString($expected, $doc);
        }
    }
}
