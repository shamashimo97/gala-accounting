<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 30);
            $table->string('source', 20);
            $table->json('params')->nullable();
            $table->string('status', 20)->default('running')->index();
            $table->json('counts')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
        });

        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hostaway_reservation_id')->unique();
            $table->unsignedBigInteger('hostaway_listing_id')->index();
            $table->foreignId('channel_id')->constrained('channels');
            $table->unsignedInteger('hostaway_channel_id')->nullable();
            $table->string('hostaway_channel_name')->nullable();
            $table->string('channel_confirmation_code')->nullable()->index();
            $table->string('hostaway_status', 40)->nullable();
            $table->string('status', 20)->index();
            $table->string('guest_name')->nullable();
            $table->unsignedSmallInteger('guests')->nullable();
            $table->dateTime('booked_at')->nullable();
            $table->date('cancelled_on')->nullable();
            $table->date('check_in')->index();
            $table->date('check_out');
            $table->unsignedSmallInteger('nights');
            $table->char('currency', 3)->default('AED');
            $table->decimal('total_guest_paid', 14, 2)->default(0);
            $table->decimal('expected_payout', 14, 2)->nullable();
            $table->string('expected_payout_source', 20)->nullable();
            $table->string('breakdown_status', 20)->default('not_applicable')->index();
            $table->unsignedBigInteger('latest_snapshot_id')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_synced_at');
            $table->timestamps();
        });

        Schema::create('reservation_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations');
            $table->longText('payload');
            $table->char('sha256', 64);
            $table->string('source', 20);
            $table->foreignId('sync_run_id')->nullable()->constrained('sync_runs');
            $table->json('changes')->nullable();
            $table->boolean('material')->default(false);
            $table->timestamp('fetched_at');
            $table->index(['reservation_id', 'id']);
        });

        Schema::create('reservation_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations');
            $table->foreignId('reservation_snapshot_id')->constrained('reservation_snapshots');
            $table->string('code', 40);
            $table->string('channel_label')->nullable();
            $table->string('source_name')->nullable();
            $table->string('source_type', 40)->nullable();
            $table->decimal('amount', 14, 2);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->index(['reservation_id', 'sort']);
        });

        Schema::create('finance_field_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('hostaway_name')->unique();
            $table->string('code', 40);
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('discrepancies', function (Blueprint $table) {
            $table->id();
            $table->string('type', 60);
            $table->string('severity', 10);
            $table->foreignId('reservation_id')->nullable()->constrained('reservations');
            $table->string('summary');
            $table->json('details')->nullable();
            $table->string('status', 20)->default('open')->index();
            $table->foreignId('owner_id')->nullable()->constrained('users');
            $table->text('resolution_note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('detected_at');
            $table->timestamp('last_detected_at');
            $table->timestamps();
            $table->index(['type', 'reservation_id', 'status']);
        });

        // Names taken from Hostaway's API documentation. Only unambiguous ones are seeded; anything else
        // arrives as "not classified", raises a discrepancy and waits for an accountant to map it.
        $now = now();
        $seed = [
            'baserate' => 'accommodation',
            'priceperextraperson' => 'extra_guest_fee',
            'petfee' => 'pet_fee',
            'cleaningfee' => 'cleaning_fee',
            'vat' => 'vat_collected',
            'damagedeposit' => 'security_deposit',
            'hostchannelfee' => 'ota_host_commission',
            'otapaymentprocessingfee' => 'ota_payment_processing',
            'paymentserviceprocessingfee' => 'ota_payment_processing',
            'airbnbclosedresolutionssum' => 'ota_resolution',
            'airbnbpayoutsum' => 'expected_payout_from_channel',
            'totalpricefromchannel' => 'total_guest_paid',
        ];

        foreach ($seed as $name => $code) {
            DB::table('finance_field_mappings')->insert(['hostaway_name' => $name, 'code' => $code, 'note' => 'Seeded from Hostaway documentation', 'created_at' => $now, 'updated_at' => $now]);
        }

        // Snapshots are append-only at the database level.
        $message = 'reservation_snapshots is append-only';

        match (DB::getDriverName()) {
            'sqlite' => collect(['UPDATE', 'DELETE'])->each(fn ($action) => DB::unprepared(
                'CREATE TRIGGER reservation_snapshots_no_'.strtolower($action)." BEFORE {$action} ON reservation_snapshots BEGIN SELECT RAISE(ABORT, '{$message}'); END"
            )),
            'mysql', 'mariadb' => collect(['UPDATE', 'DELETE'])->each(fn ($action) => DB::unprepared(
                'CREATE TRIGGER reservation_snapshots_no_'.strtolower($action)." BEFORE {$action} ON reservation_snapshots FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'"
            )),
            'pgsql' => DB::unprepared("CREATE FUNCTION reservation_snapshots_append_only() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION '{$message}'; END; $$ LANGUAGE plpgsql;
                CREATE TRIGGER reservation_snapshots_no_change BEFORE UPDATE OR DELETE ON reservation_snapshots FOR EACH ROW EXECUTE FUNCTION reservation_snapshots_append_only();"),
            default => null,
        };
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS reservation_snapshots_append_only() CASCADE');
        }

        foreach (['discrepancies', 'finance_field_mappings', 'reservation_lines', 'reservation_snapshots', 'reservations', 'sync_runs'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
