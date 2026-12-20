<?php

return [
    'qa' => [
        /*
         * Isolated simulated business records use this bundle.social team-id
         * prefix. A genuine customer connection never uses this prefix, so the
         * reset and provider-change QA commands can safely refuse anything
         * that does not match it.
         */
        'simulated_team_prefix' => env('GREPLIO_QA_SIMULATED_TEAM_PREFIX', 'simulated-team-'),

        /*
         * Exact tenant/location ids that may be used as isolated simulated
         * connected profiles. QA commands and the simulated execution path
         * refuse every location that is not on this allowlist.
         */
        'simulated_location_ids' => array_filter(array_map(
            'intval',
            explode(',', (string) env('GREPLIO_QA_SIMULATED_LOCATION_IDS', '75')),
        )),
    ],
];
