# Greplio Project Map

## Important paths
- Tenant dashboard resources: `app/Filament/Dashboard/Resources`
- Dashboard widgets: `app/Filament/Dashboard/Widgets`
- Add Location page: `app/Filament/Dashboard/Resources/Locations/Pages/AddLocationFromGoogle.php`
- Add Location Blade: `resources/views/filament/dashboard/resources/locations/pages/add-location-from-google.blade.php`
- Review resources: `app/Filament/Dashboard/Resources/*Review*`
- Advanced Monitoring resources: `app/Filament/Dashboard/Resources/*Sync*`
- Greplio services/jobs: `app/Services/Greplio`, `app/Jobs/Greplio`

## Useful test commands
- `php artisan test --compact --filter=BrandVoice`
- `php artisan test --compact --filter=Review`
- `php artisan test --compact --filter=AdvancedMonitoring`
- `php artisan test --compact tests/Feature/GreplioTenantOwnerDashboardAccessTest.php`
- `vendor/bin/pint --dirty --format agent`
- `git diff --check`

## Deploy/sanity
- `php artisan horizon:status`
- `php artisan schedule:list`
- `php artisan queue:failed`
