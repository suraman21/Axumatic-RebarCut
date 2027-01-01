<?php

declare(strict_types=1);

namespace App\Passport;

use App\Passport\Concerns\ConvertsUserIdToBinary;
use Laravel\Passport\AuthCode as PassportAuthCode;

class AuthCode extends PassportAuthCode
{
    use ConvertsUserIdToBinary;
}
