<?php

namespace App\Services\Greplio\LocationSeoSuggestions;

interface LocationSeoAiGeneratorInterface
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    public function generate(array $input): array;
}
