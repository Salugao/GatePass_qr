<?php

namespace App\Enums;

enum GateStatus: string
{
    case Active = 'active';
    case Closed = 'closed';
}
