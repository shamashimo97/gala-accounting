<?php

use Illuminate\Support\Facades\Schedule;

// Times are Dubai time. The daily Hostaway sync is the source of truth; webhooks only speed things up.
// 02:30 pro formas follow the synced data; 03:00 due pro formas become tax invoices.
Schedule::command('documents:proformas --scheduled')->dailyAt('02:30')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
Schedule::command('documents:convert --scheduled')->dailyAt('03:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
Schedule::command('hostaway:sync --scheduled')->dailyAt('02:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
// 03:30 the books are checked: every journal balances and every landlord's mirror holds.
Schedule::command('ledger:verify')->dailyAt('03:30')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
// 06:00 recurring bills that fell due become draft expenses, waiting for their invoice.
Schedule::command('expenses:recurring --scheduled')->dailyAt('06:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
// 1st of the month, 06:15: last month's referral commissions and self-billed cleaning invoice become draft expenses.
Schedule::command('payables:monthly --scheduled')->monthlyOn(1, '06:15')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
// 04:00 the eight reconciliation checks, after conversion (03:00) and the ledger check (03:30).
Schedule::command('bank:remind --scheduled')->dailyAt('08:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
Schedule::command('reconcile:run --scheduled')->dailyAt('04:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
// Phase 10: 03:45 the issued documents are checked (serials, hash chain, stored PDFs); 07:00 the daily digest.
Schedule::command('documents:verify')->dailyAt('03:45')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
Schedule::command('digest:send --scheduled')->dailyAt('07:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
// 1st of the month, 05:00: last month's statement for every property. Hostaway is re-pulled for each property first;
// a statement is finalised only when Hostaway answered and nothing differs from the books, otherwise it waits as a draft.
Schedule::command('statements:properties --scheduled')->monthlyOn(1, '05:00')->timezone(config('gala.timezone'))->withoutOverlapping()->onOneServer();
