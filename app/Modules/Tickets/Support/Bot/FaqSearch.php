<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support\Bot;

use App\Core\Headless\ContentCache;
use App\Modules\Faqs\Models\Faq;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Finds the FAQs that best answer a typed question. No AI: word matching with weights.
 *   question words ×3, answer words ×1, group name ×1, whole phrase inside the question +bonus
 * The score (0–1) is the share of the visitor's meaningful words that were found.
 */
class FaqSearch
{
    private const STOP = ['a', 'an', 'the', 'is', 'are', 'am', 'i', 'me', 'my', 'we', 'our', 'you', 'your', 'to', 'of', 'in', 'on', 'at', 'for', 'and', 'or', 'it', 'do', 'does', 'did', 'can', 'could', 'how', 'what', 'when', 'where', 'which', 'who', 'why', 'will', 'would', 'should', 'be', 'with', 'this', 'that', 'there', 'please', 'hi', 'hello', 'any', 'have', 'has', 'get', 'about', 'from', 'by', 'if', 'so', 'not', 'no', 'yes', 'want', 'need', 'know', 'tell'];

    /** @return list<array{faq: Faq, score: float}> best first */
    public static function search(string $query, int $limit = 3): array
    {
        $words = self::words($query);
        if ($words === []) {
            return [];
        }
        $phrase = Str::lower(trim($query));

        $results = [];
        foreach (self::faqs() as $entry) {
            $score = 0.0;
            foreach ($words as $word) {
                $score += match (true) {
                    in_array($word, $entry['q'], true) => 3,
                    in_array($word, $entry['a'], true) => 1,
                    in_array($word, $entry['g'], true) => 1,
                    default => 0,
                };
            }
            $normalised = $score / (3 * count($words));
            if (strlen($phrase) > 6 && str_contains($entry['question'], $phrase)) {
                $normalised += 0.3;
            }
            if ($normalised > 0) {
                $results[] = ['id' => $entry['id'], 'score' => round(min(1.0, $normalised), 3)];
            }
        }
        usort($results, fn ($a, $b) => $b['score'] <=> $a['score']);
        $results = array_slice($results, 0, $limit);

        // The cache holds plain data only; load the few winning FAQs fresh.
        $models = Faq::query()->where('is_active', true)->whereKey(array_column($results, 'id'))->get()->keyBy('id');

        return array_values(array_filter(array_map(
            fn ($r) => isset($models[$r['id']]) ? ['faq' => $models[$r['id']], 'score' => $r['score']] : null,
            $results,
        )));
    }

    /** @return list<string> */
    public static function words(string $text): array
    {
        // Tags become spaces, so "days</p><p>UPI" stays two words.
        $words = preg_split('/[^\p{L}\p{N}]+/u', Str::lower(html_entity_decode(preg_replace('/<[^>]+>/', ' ', $text) ?? $text))) ?: [];

        return array_values(array_unique(array_map(self::stem(...), array_filter($words, fn ($w) => mb_strlen($w) > 1 && ! in_array($w, self::STOP, true)))));
    }

    /** Very small stemmer: "orders" → "order", "delivered"/"delivery" → "deliver", "returning" → "return". */
    private static function stem(string $word): string
    {
        foreach (['ing', 'ies', 'ied', 'ery', 'ed', 'es', 's'] as $suffix) {
            if (mb_strlen($word) > mb_strlen($suffix) + 3 && str_ends_with($word, $suffix)) {
                return mb_substr($word, 0, -mb_strlen($suffix)).(in_array($suffix, ['ies', 'ied'], true) ? 'y' : '');
            }
        }

        return $word;
    }

    /** @return list<array{id: int, question: string, q: list<string>, a: list<string>, g: list<string>}> */
    private static function faqs(): array
    {
        // Cached; saving any FAQ bumps the content version (TouchesContent), so edits show at once.
        // Plain arrays only: the cache doesn't rebuild PHP objects (config/cache.php → serializable_classes).
        return Cache::remember('chatbot.faqs.'.ContentCache::version().'.'.app()->getLocale(), 600, fn () => Faq::query()->where('is_active', true)
            ->orderBy('sort_order')->get()
            ->map(fn (Faq $faq) => [
                'id' => (int) $faq->id,
                'question' => Str::lower($faq->question),
                'q' => self::words($faq->question),
                'a' => self::words((string) $faq->answer),
                'g' => self::words((string) $faq->group_name),
            ])->all());
    }
}
