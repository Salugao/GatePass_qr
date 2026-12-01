<?php

namespace App\Enums;

enum BackupRecordStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
}
