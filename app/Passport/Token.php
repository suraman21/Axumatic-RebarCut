<?php

declare(strict_types=1);

namespace App\Passport;

use App\Passport\Concerns\ConvertsUserIdToBinary;
use Laravel\Passport\Token as PassportToken;

class Token extends PassportToken
{
    use ConvertsUserIdToBinary;
}
