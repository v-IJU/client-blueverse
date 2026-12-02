<?php

declare(strict_types=1);

namespace App\Modules\Services\Controllers\Content;

use App\Core\Headless\ContentCache;
use App\Http\Controllers\Controller;
use App\Modules\Services\Models\Service;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

#[Group('Content · Lists', weight: 33)]
class ServiceController extends Controller
{
    /**
     * Services
     *
     * Active services, in the order set in the admin panel.
     *
     * @unauthenticated
     */
    public function index(): JsonResponse
    {
        return response()->json(['data' => ContentCache::remember('services', fn () => Service::query()->where('is_active', true)
            ->orderBy('sort_order')->get()->map->toContent()->all())]);
    }
}
