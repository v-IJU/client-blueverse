<?php

declare(strict_types=1);

namespace App\Core\Headless;

/**
 * For models shown on the website: saving or deleting one clears the Content API cache and
 * refreshes the frontend. The model says which tags: contentTags().
 */
trait TouchesContent
{
    public static function bootTouchesContent(): void
    {
        $touch = fn (self $model) => ContentChanges::touch($model->contentTags());

        static::saved($touch);
        static::deleted($touch);
    }

    /**
     * Frontend cache tags this record appears under, e.g. ['blog', 'post:hello-world'].
     *
     * @return list<string>
     */
    abstract public function contentTags(): array;
}
