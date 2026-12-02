<?php

declare(strict_types=1);

namespace App\Modules\Faqs\Controllers\Content;

use App\Core\Headless\ContentCache;
use App\Http\Controllers\Controller;
use App\Modules\Faqs\Models\Faq;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

#[Group('Content · Lists', weight: 33)]
class FaqController extends Controller
{
    /**
     * Faqs
     *
     * Active faqs, in the order set in the admin panel.
     *
     * @queryParam group string Only one FAQ group. Example: Billing
     *
     * @unauthenticated
     */
    public function index(): JsonResponse
    {
        return response()->json(['data' => ContentCache::remember('faqs.'.request()->string('group')->toString(), fn () => Faq::query()->where('is_active', true)
            ->when(request()->string('group')->toString(), fn ($q, $group) => $q->where('group_name', $group))
            ->orderBy('sort_order')->get()->map->toContent()->all())]);
    }
}
