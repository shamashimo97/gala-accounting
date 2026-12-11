<?php

use Illuminate\Support\Facades\Schedule;

// Times are Dubai time. The daily Hostaway sync is the source of truth; webhooks only speed things up.
// 02:30 pro formas follow the synced data; 03:00 due pro formas become tax invoices.
Schedule::command('documents:proformas --scheduled')->dailyAt('02:30')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
Schedule::command('documents:convert --scheduled')->dailyAt('03:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
Schedule::command('hostaway:sync --scheduled')->dailyAt('02:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
