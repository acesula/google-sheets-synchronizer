<?php

namespace App\Enums;

enum SyncStatus: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case SUCCESS = 'success';
    case FAILED = 'failed';
}
