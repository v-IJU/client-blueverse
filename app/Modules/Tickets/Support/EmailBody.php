<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use Mews\Purifier\Facades\Purifier;

/**
 * Makes an email body safe to show in the admin, and splits off the quoted earlier conversation
 * ("On Monday, Priya wrote: …") so each reply shows only what's new, with the rest collapsed.
 */
class EmailBody
{
    /** Where quoted history starts in HTML from Gmail, Outlook, Apple Mail, Thunderbird… */
    private const HTML_MARKERS = [
        '/<div[^>]+class="?[^">]*gmail_quote/i',
        '/<div[^>]+id="?divRplyFwdMsg/i',
        '/<div[^>]+id="?appendonsend/i',
        '/<blockquote[^>]+type="?cite/i',
        '/<div[^>]+class="?moz-cite-prefix/i',
        '/<hr[^>]*>\s*<div[^>]*>\s*<font[^>]*>\s*<b>\s*From:/i',
        '/-{3,}\s*Original Message\s*-{3,}/i',
    ];

    /**
     * @param  array<string, string>  $cidUrls  content-id → URL (inline images)
     * @return array{html: string, quoted: string|null, text: string}
     */
    public static function prepare(string $html, string $text, array $cidUrls = []): array
    {
        if (trim($html) === '') {
            [$visible, $quoted] = self::splitText($text);

            return [
                'html' => self::textToHtml($visible),
                'quoted' => $quoted !== null ? self::textToHtml($quoted) : null,
                'text' => $text,
            ];
        }

        foreach ($cidUrls as $cid => $url) {
            $html = str_ireplace(['cid:'.$cid, 'cid:&lt;'.$cid.'&gt;'], $url, $html);
        }
        // Only the <body>: drops <head>, <style> and <title>.
        if (preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $m)) {
            $html = $m[1];
        }

        [$visible, $quoted] = self::splitHtml($html);

        return [
            'html' => self::clean($visible),
            'quoted' => $quoted !== null ? (self::clean($quoted) ?: null) : null,
            'text' => $text !== '' ? $text : trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], "\n", $visible)))),
        ];
    }

    /** Safe HTML from staff (the Trix editor) or a plain-text email. */
    public static function clean(string $html): string
    {
        return trim((string) Purifier::clean($html, 'email'));
    }

    public static function textToHtml(string $text): string
    {
        $escaped = e(trim($text));
        $linked = preg_replace('~(https?://[^\s<]+)~', '<a href="$1" target="_blank" rel="noreferrer noopener">$1</a>', $escaped) ?? $escaped;

        return nl2br($linked);
    }

    /** @return array{0: string, 1: string|null} */
    private static function splitHtml(string $html): array
    {
        $cut = null;
        foreach (self::HTML_MARKERS as $pattern) {
            if (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE) && ($cut === null || $m[0][1] < $cut)) {
                $cut = $m[0][1];
            }
        }
        // "On Mon, 1 Dec 2026 at 10:00, Priya <p@x.com> wrote:" in plain HTML
        if (preg_match('/(<(?:div|p)[^>]*>\s*)?On [^<]{6,250}wrote:/i', $html, $m, PREG_OFFSET_CAPTURE) && ($cut === null || $m[0][1] < $cut)) {
            $cut = $m[0][1];
        }
        if ($cut === null || $cut < 5) {
            return [$html, null];
        }

        return [substr($html, 0, $cut), substr($html, $cut)];
    }

    /** @return array{0: string, 1: string|null} */
    private static function splitText(string $text): array
    {
        $lines = preg_split("/\r?\n/", $text) ?: [];
        foreach ($lines as $i => $line) {
            $quoteStarts = preg_match('/^On .{6,250}wrote:\s*$/i', trim($line))
                || preg_match('/^-{3,}\s*Original Message\s*-{3,}/i', trim($line))
                || (str_starts_with(ltrim($line), '>') && $i > 0 && collect(array_slice($lines, $i))->filter(fn ($l) => trim($l) !== '')->every(fn ($l) => str_starts_with(ltrim($l), '>')));
            if ($quoteStarts && $i > 0) {
                return [implode("\n", array_slice($lines, 0, $i)), implode("\n", array_slice($lines, $i))];
            }
        }

        return [$text, null];
    }
}
