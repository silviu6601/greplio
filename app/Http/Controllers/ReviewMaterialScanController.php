<?php

namespace App\Http\Controllers;

use App\Models\ReviewGrowthMaterial;
use App\Services\ReviewManager\ReviewGrowthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReviewMaterialScanController extends Controller
{
    public function __invoke(Request $request, ReviewGrowthService $service, string $uuid): RedirectResponse
    {
        $material = ReviewGrowthMaterial::query()->where('uuid', $uuid)->first();
        abort_if($material === null, 404);

        $service->recordScan($material, $request);

        return redirect()->away($material->review_url);
    }
}
