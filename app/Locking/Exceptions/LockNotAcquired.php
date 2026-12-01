<?php

namespace App\Locking\Exceptions;

final class LockNotAcquired extends MutexException
{
    public static function forName(string $name): self
    {
        return new self("Lock [{$name}] is held by another owner.");
    }
}
