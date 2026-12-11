<?php

use Illuminate\Support\Facades\Schedule;

// Times are Dubai time. The daily Hostaway sync is the source of truth; webhooks only speed things up.
Schedule::command('hostaway:sync --scheduled')->dailyAt('02:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
