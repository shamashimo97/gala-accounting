<?php

namespace Tests\Feature\MasterData;

use App\Enums\FeeBasis;
use App\Enums\Role;
use App\Enums\VatMode;
use App\Exceptions\MissingFeeAgreementException;
use App\Models\AuditLog;
use App\Models\FeeAgreement;
use App\Models\Property;
use App\Services\MasterData\FeeAgreementService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class FeeAgreementTest extends TestCase
{
    use RefreshDatabase;

    private function fees(): FeeAgreementService
    {
        return app(FeeAgreementService::class);
    }

    /** [RULE] A reservation always uses the agreement in force on its check-in date. */
    public function test_the_agreement_in_force_on_the_check_in_date_is_used(): void
    {
        $property = Property::factory()->create();
        $accountant = $this->userWithRole(Role::Accountant);

        $first = $this->fees()->set($property, ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01'], $accountant);
        $second = $this->fees()->set($property, ['fee_percent' => '18', 'vat_mode' => 'inclusive', 'valid_from' => '2026-11-01'], $accountant);

        // Adding the second agreement end-dated the first the day before.
        $this->assertSame('2026-10-31', $first->fresh()->valid_to->format('Y-m-d'));
        $this->assertNull($second->valid_to);

        $cases = [
            '2025-12-31' => null,
            '2026-01-01' => $first->id,
            '2026-06-15' => $first->id,
            '2026-10-31' => $first->id,
            '2026-11-01' => $second->id,
            '2027-03-01' => $second->id,
        ];

        foreach ($cases as $checkIn => $expected) {
            $this->assertSame($expected, $this->fees()->inForceOn($property, $checkIn)?->id, "check-in {$checkIn}");
        }

        // A stay booked in October that checks in on 1 November uses the November terms.
        $agreement = $this->fees()->requireForInvoicing($property, '2026-11-01');
        $this->assertSame('18.00', $agreement->fee_percent);
        $this->assertSame(VatMode::Inclusive, $agreement->vat_mode);

        $this->expectException(MissingFeeAgreementException::class);
        $this->fees()->requireForInvoicing($property, '2025-12-31');
    }

    public function test_overlapping_agreements_are_rejected(): void
    {
        $property = Property::factory()->create();
        $this->fees()->set($property, ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01', 'valid_to' => '2026-06-30']);
        $this->fees()->set($property, ['fee_percent' => '18', 'vat_mode' => 'exclusive', 'valid_from' => '2026-07-01']);

        foreach ([
            ['valid_from' => '2026-03-01', 'valid_to' => '2026-03-31'], // inside the first
            ['valid_from' => '2025-12-01', 'valid_to' => '2026-01-01'], // touches the first day
            ['valid_from' => '2026-06-30'],                             // open-ended over both
            ['valid_from' => '2026-07-01'],                             // same start as the open one
        ] as $dates) {
            try {
                $this->fees()->set($property, ['fee_percent' => '15', 'vat_mode' => 'exclusive'] + $dates);
                $this->fail('Overlap accepted: '.json_encode($dates));
            } catch (ValidationException) {
            }
        }

        $this->assertSame(2, FeeAgreement::count());

        // A gap-free earlier period is fine.
        $this->fees()->set($property, ['fee_percent' => '15', 'vat_mode' => 'exclusive', 'valid_from' => '2025-01-01', 'valid_to' => '2025-12-31']);
        $this->assertSame(3, FeeAgreement::count());
    }

    public function test_fee_percent_basis_and_vat_mode_are_validated(): void
    {
        $property = Property::factory()->create();

        foreach ([
            ['fee_percent' => '0', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01'],
            ['fee_percent' => '101', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01'],
            ['fee_percent' => '18.555', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01'],
            ['fee_percent' => '20', 'vat_mode' => 'maybe', 'valid_from' => '2026-01-01'],
            ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'fee_basis' => 'vibes', 'valid_from' => '2026-01-01'],
            ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'valid_from' => '01/01/2026'],
            ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'valid_from' => '2026-02-01', 'valid_to' => '2026-01-01'],
        ] as $input) {
            try {
                $this->fees()->set($property, $input);
                $this->fail('Accepted: '.json_encode($input));
            } catch (ValidationException) {
            }
        }

        $this->assertSame(0, FeeAgreement::count());
    }

    public function test_basis_defaults_to_the_setting_and_all_bases_are_supported(): void
    {
        $property = Property::factory()->create();

        $default = $this->fees()->set($property, ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01', 'valid_to' => '2026-01-31']);
        $this->assertSame(FeeBasis::NetOfOtaAndPassThrough, $default->fee_basis);

        app(Settings::class)->set('fee_basis_default', 'net_payout');
        $changed = $this->fees()->set($property, ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'valid_from' => '2026-02-01', 'valid_to' => '2026-02-28']);
        $this->assertSame(FeeBasis::NetPayout, $changed->fee_basis);

        $month = 3;
        foreach (FeeBasis::cases() as $basis) {
            $from = sprintf('2026-%02d-01', $month++);
            $agreement = $this->fees()->set($property, ['fee_percent' => '15.5', 'vat_mode' => 'inclusive', 'fee_basis' => $basis->value, 'valid_from' => $from, 'valid_to' => substr($from, 0, 8).'28']);
            $this->assertSame($basis, $agreement->fee_basis);
            $this->assertSame('15.50', $agreement->fee_percent);
        }
    }

    public function test_unconfirmed_agreements_cannot_be_invoiced_until_a_human_confirms(): void
    {
        $property = Property::factory()->create();
        $agreement = $this->fees()->set($property, ['fee_percent' => '5', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01'], confirmedBy: null, source: 'import');

        $this->assertFalse($agreement->isConfirmed());
        $this->assertSame($agreement->id, $this->fees()->inForceOn($property, '2026-05-01')->id);

        try {
            $this->fees()->requireForInvoicing($property, '2026-05-01');
            $this->fail('An unconfirmed agreement was accepted for invoicing.');
        } catch (MissingFeeAgreementException $e) {
            $this->assertStringContainsString('not been confirmed', $e->getMessage());
        }

        $accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($this->userWithRole(Role::Operations))->post("/fee-agreements/{$agreement->id}/confirm")->assertForbidden();
        $this->actingAs($accountant)->post("/fee-agreements/{$agreement->id}/confirm")->assertSessionHasNoErrors();

        $confirmed = $this->fees()->requireForInvoicing($property, '2026-05-01');
        $this->assertSame($accountant->id, $confirmed->confirmed_by);
    }

    public function test_only_accountant_or_super_admin_can_add_agreements_and_changes_are_audited(): void
    {
        $property = Property::factory()->create();
        $payload = ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'valid_from' => '2026-10-01'];

        $this->actingAs($this->userWithRole(Role::Operations))->post("/properties/{$property->id}/fee-agreements", $payload)->assertForbidden();
        $this->actingAs($this->userWithRole(Role::ReadOnly))->post("/properties/{$property->id}/fee-agreements", $payload)->assertForbidden();

        $accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($accountant)->post("/properties/{$property->id}/fee-agreements", $payload)->assertSessionHasNoErrors();

        $agreement = FeeAgreement::sole();
        $this->assertTrue($agreement->isConfirmed());
        $this->assertSame($accountant->id, $agreement->confirmed_by);

        $log = AuditLog::where('auditable_type', FeeAgreement::class)->where('event', 'created')->sole();
        $this->assertSame($accountant->id, $log->user_id);
        $this->assertSame('20.00', $log->after['fee_percent']);
    }

    public function test_agreements_cannot_be_deleted(): void
    {
        $agreement = $this->fees()->set(Property::factory()->create(), ['fee_percent' => '20', 'vat_mode' => 'exclusive', 'valid_from' => '2026-01-01']);

        $this->expectException(LogicException::class);
        $agreement->delete();
    }
}
