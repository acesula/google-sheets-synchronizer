<?php

namespace App\Enums;

enum SyncStatus: string
{
    case RUNNING = 'running';
    case SUCCESS = 'success';
    case FAILED = 'failed';
}
