<?php

namespace App\Enums;

enum GateTransactionDirection: string
{
    case Entry = 'entry';
    case Exit = 'exit';
}
