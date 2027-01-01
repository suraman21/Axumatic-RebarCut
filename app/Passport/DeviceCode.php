<?php

declare(strict_types=1);

namespace App\Passport;

use App\Passport\Concerns\ConvertsUserIdToBinary;
use Laravel\Passport\DeviceCode as PassportDeviceCode;

class DeviceCode extends PassportDeviceCode
{
    use ConvertsUserIdToBinary;
}
