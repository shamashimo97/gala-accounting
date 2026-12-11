<?php

namespace App\Enums;

enum AuditSource: string
{
    case Ui = 'ui';
    case Mcp = 'mcp';
    case Sync = 'sync';
    case Scheduler = 'scheduler';
    /** Artisan commands run by hand (e.g. creating the first admin). */
    case Console = 'console';
}
