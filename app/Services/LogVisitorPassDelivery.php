<?php

namespace App\Services;

use App\Contracts\VisitorPassDelivery;
use App\Models\GatePass;
use App\Models\VisitorRegistration;
use Illuminate\Support\Facades\Log;

class LogVisitorPassDelivery implements VisitorPassDelivery
{
    public function deliver(VisitorRegistration $registration, GatePass $pass): bool
    {
        Log::info('Visitor pass delivery provider stub invoked.', [
            'visitor_registration_id' => $registration->id,
            'gate_pass_id' => $pass->id,
            'channel' => 'sms_stub',
        ]);

        return true;
    }
}
