<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gala Guests itself: one row.
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('legal_name');
            $table->string('trade_licence_no')->nullable();
            $table->string('trn', 15)->nullable();
            $table->text('address')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('bank_name')->nullable();
            $table->string('bank_account_name')->nullable();
            $table->string('bank_iban', 34)->nullable();
            $table->string('bank_swift', 11)->nullable();
            $table->string('logo_path')->nullable();
            $table->text('invoice_footer')->nullable();
            $table->timestamps();
        });

        Schema::create('landlords', function (Blueprint $table) {
            $table->id();
            $table->char('code', 6)->unique(); // LL0007, immutable
            $table->string('legal_name');
            $table->string('type', 20);
            $table->string('id_document_type', 30)->nullable();
            $table->text('id_document_ref')->nullable(); // encrypted at rest, redacted in the audit log
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('vat_registered')->nullable(); // null = not yet confirmed
            $table->string('trn', 15)->nullable();
            $table->string('vat_period_type', 20)->nullable(); // quarterly | monthly
            $table->string('vat_stagger', 20)->nullable();
            $table->boolean('gala_files_return')->default(false);
            $table->string('bank_name')->nullable();
            $table->string('bank_account_name')->nullable();
            $table->string('bank_iban', 34)->nullable();
            $table->string('bank_swift', 11)->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained('landlords');
            $table->string('official_name'); // from the title deed, not the Hostaway nickname
            $table->string('building')->nullable();
            $table->string('unit_no', 50)->nullable();
            $table->string('community')->nullable();
            $table->string('title_deed_no', 100)->nullable()->unique();
            $table->string('plot_no', 100)->nullable();
            $table->decimal('size_sqft', 10, 2)->nullable();
            $table->unsignedTinyInteger('bedrooms')->nullable();
            $table->string('property_type', 30)->nullable();
            $table->string('dtcm_permit_no', 100)->nullable();
            $table->string('invoice_address_override')->nullable();
            $table->string('status', 20)->default('onboarding');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('property_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('status', 20);
            $table->date('effective_from');
            $table->text('note')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->morphs('attachable');
            $table->string('type', 40);
            $table->string('original_name');
            $table->string('disk', 40);
            $table->string('path');
            $table->string('mime', 150)->nullable();
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64)->index();
            $table->foreignId('uploaded_by')->nullable()->constrained('users');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('fee_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->decimal('fee_percent', 5, 2);
            $table->string('fee_basis', 40);
            $table->string('vat_mode', 20);
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->foreignId('attachment_id')->nullable()->constrained('attachments');
            $table->string('source', 20)->default('ui');
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['property_id', 'valid_from']);
        });

        Schema::create('channels', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('channel_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained('channels');
            $table->unsignedInteger('hostaway_channel_id')->nullable()->unique();
            $table->string('hostaway_channel_name')->nullable()->unique(); // lower-case, trimmed
            $table->timestamps();
        });

        Schema::create('hostaway_listings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hostaway_listing_id')->unique();
            $table->string('name');
            $table->foreignId('property_id')->nullable()->constrained('properties');
            $table->boolean('internal_only')->default(false); // internal log listings: never invoiced
            $table->string('internal_only_reason')->nullable();
            $table->foreignId('mapped_by')->nullable()->constrained('users');
            $table->timestamp('mapped_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        $this->seedChannels();
    }

    public function down(): void
    {
        foreach (['hostaway_listings', 'channel_mappings', 'channels', 'fee_agreements', 'attachments', 'property_status_histories', 'properties', 'landlords', 'companies'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** Reference data. Mappings are a starting point; admins can override them on the Channels screen. */
    private function seedChannels(): void
    {
        $now = now();
        $channels = [
            'airbnb' => 'Airbnb',
            'booking_com' => 'Booking.com',
            'expedia' => 'Expedia',
            'travel_station' => 'Travel Station',
            'blueground' => 'Blueground',
            'direct' => 'Direct',
            'other' => 'Other',
        ];

        $sort = 0;
        foreach ($channels as $code => $name) {
            DB::table('channels')->insert(['code' => $code, 'name' => $name, 'sort' => $sort += 10, 'created_at' => $now, 'updated_at' => $now]);
        }

        $ids = DB::table('channels')->pluck('id', 'code');

        $mappings = [
            ['airbnb', 2018, 'airbnbofficial'],
            ['airbnb', null, 'airbnb'],
            ['booking_com', 2005, 'bookingcom'],
            ['booking_com', null, 'booking.com'],
            ['expedia', 2007, 'expedia'],
            ['direct', 2000, 'direct'],
            ['direct', 2013, 'bookingengine'],
            ['travel_station', null, 'travel station'],
            ['blueground', null, 'blueground'],
        ];

        foreach ($mappings as [$code, $hostawayId, $hostawayName]) {
            DB::table('channel_mappings')->insert([
                'channel_id' => $ids[$code],
                'hostaway_channel_id' => $hostawayId,
                'hostaway_channel_name' => $hostawayName,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
