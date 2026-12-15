<?php

namespace App\Console\Commands;

use App\Enums\AuditSource;
use App\Enums\Role;
use App\Mail\DailyDigestMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Digest\DailyDigest;
use App\Support\AuditContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class DigestSendCommand extends Command
{
    protected $signature = 'digest:send {--scheduled : Run as the scheduler} {--dry-run : Print it instead of sending}';

    protected $description = 'Email the daily digest to the Owner and the accountants';

    public function handle(DailyDigest $digest, AuditContext $audit): int
    {
        $data = $digest->build();

        if ($this->option('dry-run')) {
            foreach ($data['sections'] as $s) {
                $this->info($s['title']);
                foreach ($s['items'] as $item) {
                    $this->line('  - '.$item);
                }
            }

            return self::SUCCESS;
        }

        $to = User::where('is_active', true)->whereIn('role', [Role::SuperAdmin->value, Role::Accountant->value])->pluck('email')->all();
        $audit->runAs($this->option('scheduled') ? AuditSource::Scheduler : AuditSource::Console, function () use ($to, $data) {
            if ($to !== []) {
                Mail::to($to)->send(new DailyDigestMail($data));
            }
            AuditLog::record('digest.sent', meta: ['date' => $data['date'], 'attention' => $data['attention'], 'recipients' => count($to)]);
        });

        $this->line('Digest for '.$data['date'].' sent to '.count($to).' person(s).');

        return self::SUCCESS;
    }
}
