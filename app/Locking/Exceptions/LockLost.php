<?php

namespace App\Locking\Exceptions;

final class LockLost extends MutexException
{
    public static function forName(string $name): self
    {
        return new self("Lock [{$name}] is no longer held by this owner.");
    }
}
