<?php

declare(strict_types=1);

namespace App\Modules\Sliders\Controllers\Content;

use App\Core\Headless\ContentCache;
use App\Http\Controllers\Controller;
use App\Modules\Sliders\Models\Slider;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

#[Group('Content · Lists', weight: 33)]
class SliderController extends Controller
{
    /**
     * Sliders
     *
     * Active sliders, in the order set in the admin panel.
     *
     * @unauthenticated
     */
    public function index(): JsonResponse
    {
        return response()->json(['data' => ContentCache::remember('sliders', fn () => Slider::query()->where('is_active', true)
            ->orderBy('sort_order')->get()->map->toContent()->all())]);
    }
}
