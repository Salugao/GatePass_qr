<?php

namespace App\Enums;

enum BackupRecordType: string
{
    case Database = 'database';
    case Files = 'files';
    case Full = 'full';
}
