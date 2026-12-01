<?php

namespace App\Contracts;

use App\Models\GatePass;
use App\Models\VisitorRegistration;

interface VisitorPassDelivery
{
    public function deliver(VisitorRegistration $registration, GatePass $pass): bool;
}
