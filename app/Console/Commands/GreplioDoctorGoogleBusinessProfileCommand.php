<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\GoogleBusinessProfileReadinessService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:doctor-google-business-profile {--tenant-id=} {--location-id=}')]
#[Description('Print safe Google Business Profile OAuth readiness without calling Google.')]
class GreplioDoctorGoogleBusinessProfileCommand extends Command
{
    public function handle(GoogleBusinessProfileReadinessService $readinessService): int
    {
        if (! filled($this->option('tenant-id'))) {
            $this->error('The --tenant-id option is required.');

            return self::INVALID;
        }

        $tenant = Tenant::query()->whereKey((int) $this->option('tenant-id'))->first();

        if ($tenant === null) {
            $this->error('No tenant was found for the provided tenant id.');

            return self::FAILURE;
        }

        $location = null;

        if (filled($this->option('location-id'))) {
            $location = Location::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey((int) $this->option('location-id'))
                ->first();

            if ($location === null) {
                $this->error('No location was found for the provided tenant and location id.');

                return self::FAILURE;
            }
        }

        $readiness = $readinessService->readiness($tenant, $location);

        $this->line('enabled: '.$this->yesNo($readiness['enabled']));
        $this->line('has_client_id: '.$this->yesNo($readiness['has_client_id']));
        $this->line('has_client_secret: '.$this->yesNo($readiness['has_client_secret']));
        $this->line('redirect_uri_configured: '.$this->yesNo($readiness['has_redirect_uri']));
        $this->line('scopes_configured: '.($readiness['configured_scopes'] === [] ? 'none' : implode(', ', $readiness['configured_scopes'])));
        $this->line('required_scope_present: '.$this->yesNo($readiness['required_scope_present']));
        $this->line('location_google_identity: '.$this->yesNo($readiness['has_google_identity']));
        $this->line('place_id_or_cid_present: '.$this->yesNo($readiness['has_place_id_or_cid']));
        $this->line('can_connect: '.$this->yesNo($readiness['can_connect']));
        $this->line('can_publish: '.$this->yesNo($readiness['can_publish']));
        $this->line('status: '.$readiness['status']);
        $this->line('missing_configuration: '.$this->listValue($readiness['missing_configuration']));
        $this->line('missing_location_requirements: '.$this->listValue($readiness['missing_location_requirements']));
        $this->line('next_steps: '.$this->listValue($readiness['next_steps']));
        $this->line('external_google_call_attempted: no');

        return self::SUCCESS;
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    /**
     * @param  array<int, string>  $values
     */
    private function listValue(array $values): string
    {
        return $values === [] ? 'none' : implode(', ', $values);
    }
}
