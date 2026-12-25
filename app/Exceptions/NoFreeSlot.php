<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Another request at the same moment took the last fleet slot.
 */
class NoFreeSlot extends RuntimeException
{
}
