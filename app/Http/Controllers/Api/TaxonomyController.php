<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\Contracts\TaxonomyRepositoryInterface;
use Illuminate\Http\JsonResponse;

/**
 * The classification tree (statement → main class → sub-classes) as the classifier page has it (its app-config), for the
 * React front end, which read it from that page's HTML before (2026-12-04).
 */
class TaxonomyController extends Controller
{
    public function index(TaxonomyRepositoryInterface $taxonomy): JsonResponse
    {
        return response()->json($taxonomy->map());
    }
}
