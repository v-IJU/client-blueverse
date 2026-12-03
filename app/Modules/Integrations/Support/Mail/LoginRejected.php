<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Mail;

use App\Modules\Integrations\Support\Hub\ReconnectRequired;

/**
 * An IMAP / SMTP server refused the login. Usually a wrong or changed password, but Gmail and others
 * also refuse a valid app password now and then (busy servers, too many logins). FetchMailbox retries
 * it and only asks for "Reconnect" when the refusals continue (INTEGRATIONS.md, "Reconnect needed").
 */
class LoginRejected extends ReconnectRequired {}
