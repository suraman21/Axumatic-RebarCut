<?php

declare(strict_types=1);

namespace App\Passport;

use App\Passport\Concerns\ConvertsOwnerIdToBinary;
use Laravel\Passport\Client as PassportClient;

class Client extends PassportClient
{
    use ConvertsOwnerIdToBinary;
}
