<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_match_the_brief(): void
    {
        $this->assertSame([
            'date_of_supply_rule' => 'check_in',
            'conversion_offset_days' => 14,
            'serial_scheme_gala' => 'per_landlord_with_master_register',
            'long_stay_invoicing' => 'periodic_monthly',
            'long_stay_threshold_nights' => 30,
            'guest_vat_rule' => 'hostaway_line_else_inclusive',
            'fee_base_guest_vat' => 'exclude',
            'cleaning_fee_treatment' => 'gala_recovers',
            'booking_fee_vat_percent' => '5.00',
            'expedia_commission_percent' => '23.50',
            'expedia_uplift_treatment' => 'vat_and_municipality',
            'unregistered_vat_collected' => 'hold',
            'fee_basis_default' => 'net_of_ota_and_pass_through',
            'vat_rate' => '5.00',
            'vat_stagger' => 'jan_mar',
            'input_vat_claim_rule' => 'fta_window',
            'vat_first_return_in_app' => '2026-Q4',
            'vat_threshold_mandatory' => '375000.00',
            'vat_threshold_voluntary' => '187500.00',
            'payout_tolerance' => '1.00',
            'bank_cycle_1_end' => 10,
            'bank_cycle_2_end' => 20,
            'bank_upload_grace_days' => 3,
            'bank_match_days' => 7,
            'bank_match_tolerance_amount' => '1.00',
            'bank_match_tolerance_percent' => '0.50',
            'bank_auto_confidence' => 95,
            'bank_ai_enabled' => false,
            'document_ai_enabled' => false,
            'missing_money_days' => 10,
            'missing_money_days_expedia' => 35,
            'einvoicing_enabled' => false,
            'einvoicing_format' => 'pint_ae_json',
        ], app(Settings::class)->all());
    }

    public function test_values_are_stored_typed_and_audited(): void
    {
        $settings = app(Settings::class);

        $settings->set('conversion_offset_days', '10');
        $settings->set('date_of_supply_rule', 'check_out');
        $settings->set('vat_rate', '5');
        $settings->set('einvoicing_enabled', '1');

        $fresh = new Settings;
        $this->assertSame(10, $fresh->get('conversion_offset_days'));
        $this->assertSame('check_out', $fresh->get('date_of_supply_rule'));
        $this->assertSame('5.00', $fresh->get('vat_rate'));
        $this->assertTrue($fresh->get('einvoicing_enabled'));

        $settings->set('conversion_offset_days', 12);
        $log = AuditLog::where('auditable_type', Setting::class)->where('event', 'updated')->sole();
        $this->assertSame(10, $log->before['value']);
        $this->assertSame(12, $log->after['value']);
    }

    public function test_setting_the_same_value_writes_nothing(): void
    {
        app(Settings::class)->set('conversion_offset_days', 14);

        $this->assertSame(0, Setting::count());
        $this->assertSame(0, AuditLog::count());
    }

    public function test_invalid_values_are_rejected(): void
    {
        $settings = app(Settings::class);

        foreach ([
            ['date_of_supply_rule', 'whenever'],
            ['conversion_offset_days', -1],
            ['conversion_offset_days', 'soon'],
            ['conversion_offset_days', '3.5'],
            ['serial_scheme_gala', 'random'],
            ['vat_rate', 'five'],
            ['einvoicing_enabled', 'maybe'],
        ] as [$key, $value]) {
            try {
                $settings->set($key, $value);
                $this->fail("{$key} accepted ".var_export($value, true));
            } catch (ValidationException) {
            }
        }

        $this->assertSame(0, Setting::count());

        $this->expectException(InvalidArgumentException::class);
        $settings->set('not_a_setting', 1);
    }

    public function test_only_super_admin_can_change_settings(): void
    {
        $payload = ['settings' => array_merge(app(Settings::class)->all(), ['conversion_offset_days' => 30, 'einvoicing_enabled' => 0])];

        foreach ([Role::Accountant, Role::Operations, Role::ReadOnly] as $role) {
            $this->actingAs($this->userWithRole($role))->put('/settings', $payload)->assertForbidden();
        }
        $this->assertSame(14, (new Settings)->get('conversion_offset_days'));

        $this->actingAs($this->userWithRole(Role::SuperAdmin))->put('/settings', $payload)->assertSessionHasNoErrors();
        $this->assertSame(30, (new Settings)->get('conversion_offset_days'));
    }

    public function test_settings_screen_rejects_bad_input(): void
    {
        $payload = ['settings' => array_merge(app(Settings::class)->all(), ['date_of_supply_rule' => 'bogus', 'einvoicing_enabled' => 0])];

        $this->actingAs($this->userWithRole(Role::SuperAdmin))->put('/settings', $payload)->assertSessionHasErrors('settings.date_of_supply_rule');
        $this->assertSame(0, Setting::count());
    }
}
