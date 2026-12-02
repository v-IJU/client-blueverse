<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Mail;

use Carbon\CarbonImmutable;

/** One email as a driver fetched it: the full raw message (RFC 822 / MIME) plus the provider's id. */
final class FetchedEmail
{
    public function __construct(
        public readonly string $externalId,
        public readonly string $raw,
        public readonly CarbonImmutable $receivedAt,
        public readonly ?string $threadId = null,
    ) {}
}
