<?php

namespace App\Enums;

enum SyncMode: string
{
    case UPSERT = 'upsert';

    case APPEND = 'append';

    case REPLACE = 'replace';
}
