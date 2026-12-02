<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use App\Core\Tenancy\Tenancy;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Attachments live on the private "tickets" disk (config/filesystems.php), per tenant in SaaS mode. */
class TicketFiles
{
    public static function disk(): Filesystem
    {
        return Storage::disk('tickets');
    }

    public static function put(string $contents, string $name): string
    {
        $path = self::folder().'/'.Str::random(40).self::extension($name);
        self::disk()->put($path, $contents, ['visibility' => 'private']);

        return $path;
    }

    public static function store(UploadedFile $file): string
    {
        return (string) self::disk()->putFileAs(self::folder(), $file, Str::random(40).self::extension($file->getClientOriginalName()), ['visibility' => 'private']);
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            try {
                self::disk()->delete($path);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private static function folder(): string
    {
        $tenant = Tenancy::tenant()?->getTenantKey();

        return ($tenant !== null ? 'tenant'.$tenant : 'central').'/'.now()->format('Y/m');
    }

    private static function extension(string $name): string
    {
        $ext = strtolower(preg_replace('/[^a-z0-9]/i', '', pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin');

        return '.'.substr($ext, 0, 10);
    }
}
