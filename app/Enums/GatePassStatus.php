<?php

namespace App\Enums;

enum GatePassStatus: string
{
    case Active = 'active';
    case Consumed = 'consumed';
    case Suspended = 'suspended';
    case Revoked = 'revoked';
    case Expired = 'expired';
}
