<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Hub;

use RuntimeException;

/** Access was removed by the account owner (or expired for good): the admin must click "Reconnect". */
class ReconnectRequired extends RuntimeException {}
