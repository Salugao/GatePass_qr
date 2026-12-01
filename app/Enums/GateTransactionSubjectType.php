<?php

namespace App\Enums;

enum GateTransactionSubjectType: string
{
    case Member = 'member';
    case Visitor = 'visitor';
}
