<?php

namespace App\Support;

use App\Models\User;

class PremiseImportAccess
{
    public const EMAIL = 'admin@esewa.test';

    public static function allows(?User $user): bool
    {
        return $user !== null
            && strcasecmp($user->email, self::EMAIL) === 0;
    }
}
