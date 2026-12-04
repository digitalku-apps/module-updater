<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater;

use RuntimeException;

/** An update step failed; the message is shown to the admin. */
class UpdateFailed extends RuntimeException {}
