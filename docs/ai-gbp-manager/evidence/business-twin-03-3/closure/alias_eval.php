<?php

/* The service-alias task on invented services: what it lists, and whether matching then catches rewordings. */
require '/root/project/greplio/vendor/autoload.php';
$app = require '/root/project/greplio/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Models\Location;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\BusinessTwin\ServiceAliases;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// service, category, wording that must be caught, wording that must not be.
$cases = [
    ['Teeth whitening', 'Dental clinic', ['We can whiten your teeth.', 'Ask about tooth bleaching.', 'Blanqueamiento dental disponible.', 'Albire dentară profesională.'], ['Professional teeth cleaning.', 'We repaint white walls.']],
    ['Dental implants', 'Dental clinic', ['Implant dentistry available.', 'Implanturi dentare.', 'Replace a missing tooth with an implant.'], ['Dental cleaning and checkups.', 'Crowns and fillings.']],
    ['Water heater installation', 'Plumber', ['We install water heaters.', 'Instalación de calentadores de agua.'], ['Water heater repair.', 'Drain cleaning.']],
    ['Same day delivery', 'Florist', ['Flowers delivered the same day.', 'Entrega el mismo día.'], ['Order for next week.', 'Wedding bouquets.']],
    ['Emergency lockout', 'Locksmith', ['Locked out? We come at any hour.', 'Deschideri de urgență pentru uși blocate.'], ['New keys cut while you wait.']],
    ['Balayage', 'Hair salon', ['Hand-painted highlights by our team.', 'Ask for a balayage.'], ['Classic haircut.', 'Beard trim.']],
    ['Brake repair', 'Auto repair shop', ['We fix your brakes.', 'Reparación de frenos.'], ['Oil change.', 'Body work and paint.']],
    ['Catering', 'Bakery', ['We cater your events.', 'Food for your party, delivered.'], ['Fresh bread every morning.']],
];
$context = app(BusinessIntelligenceContext::class);
$aliases = app(ServiceAliases::class);
$location = Location::findOrFail(92);
$results = [];
DB::beginTransaction(); // nothing about the location is kept
foreach ($cases as [$service, $category, $catch, $leave]) {
    $started = microtime(true);
    $list = $aliases->generate($location, $service, $category) ?? [];
    $terms = [$service, ...$list];
    $results[] = ['service' => $service, 'aliases' => $list, 'ms' => (int) ((microtime(true) - $started) * 1000),
        'caught' => array_map(fn (string $t): array => [$t, $context->mentionsAny($t, $terms)], $catch),
        'caught_without_aliases' => array_map(fn (string $t): array => [$t, $context->mentionsAny($t, [$service])], $catch),
        'left_alone' => array_map(fn (string $t): array => [$t, ! $context->mentionsAny($t, $terms)], $leave)];
}
DB::rollBack();
file_put_contents($argv[1], json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
foreach ($results as $r) {
    echo $r['service'], ' caught ', count(array_filter(array_column($r['caught'], 1))), '/', count($r['caught']), ' (words only ', count(array_filter(array_column($r['caught_without_aliases'], 1))), ') false hits ', count(array_filter($r['left_alone'], fn ($x) => ! $x[1])), PHP_EOL;
}
