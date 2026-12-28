<?php

declare(strict_types=1);

namespace DbSimply;

use RuntimeException;

/**
 * A failure whose message is safe, and meant, to be shown to the user.
 */
class UserError extends RuntimeException
{
    /**
     * @param  ?int  $retryAfter  seconds after which the same request may work, for the Retry-After header
     */
    public function __construct(string $message, public readonly int $status = 422, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}
