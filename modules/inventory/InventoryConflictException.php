<?php

namespace Modules\Inventory;

use RuntimeException;

class InventoryConflictException extends RuntimeException
{
    /** @param  array<string, mixed>  $preview */
    public function __construct(string $message, public array $preview = [])
    {
        parent::__construct($message);
    }
}
