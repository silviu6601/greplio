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
    ],
];
