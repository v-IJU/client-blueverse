<?php

declare(strict_types=1);

namespace App\Modules\Testimonials\Controllers\Content;

use App\Core\Headless\ContentCache;
use App\Http\Controllers\Controller;
use App\Modules\Testimonials\Models\Testimonial;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

#[Group('Content · Lists', weight: 33)]
class TestimonialController extends Controller
{
    /**
     * Testimonials
     *
     * Active testimonials, in the order set in the admin panel.
     *
     * @unauthenticated
     */
    public function index(): JsonResponse
    {
        return response()->json(['data' => ContentCache::remember('testimonials', fn () => Testimonial::query()->where('is_active', true)
            ->latest()->get()->map->toContent()->all())]);
    }
}
