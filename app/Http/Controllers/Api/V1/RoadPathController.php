<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\RoadPathService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Road paths for the live map: the map sends each driver's points in visiting order
 * (start, then the remaining stops) and gets the street route back as encoded polylines.
 * A null entry means "draw a straight line".
 */
class RoadPathController extends Controller
{
    public function __construct(private readonly RoadPathService $roads) {}

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'paths'       => 'required|array|max:20',
            'paths.*'     => 'array|max:150',
            'paths.*.*'   => 'array|size:2',
            'paths.*.*.0' => 'numeric|between:-90,90',
            'paths.*.*.1' => 'numeric|between:-180,180',
        ]);

        return response()->json([
            'data'    => $this->roads->many($data['paths']),
            'enabled' => $this->roads->isConfigured(),
        ]);
    }
}
