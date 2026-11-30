<?php

namespace Tests\Feature;

use App\Domain\Audit\Data\AuditContext;
use App\Domain\Audit\Data\ContractData;
use App\Domain\Audit\Data\InvoiceLineData;
use App\Domain\Audit\Models\AuditFinding;
use App\Domain\Audit\Rules\AuditEngine;
use App\Domain\Audit\Rules\RateOverchargeRule;
use App\Domain\Audit\Rules\RuleRegistry;
use App\Domain\Audit\Rules\UnauthorizedSurchargeRule;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Invoices\Models\Invoice;
use App\Enums\Role;
use App\Models\Carrier;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\ContractsSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The audit engine must judge each line against the rate card of the invoice's
 * own carrier and enforce that card's surcharge caps.
 *
 * These tests run the real rules against the real seeded contracts, so they
 * prove the per-carrier tariffs and caps are not only stored but actually
 * consumed - and that one carrier's card is never applied to another's line.
 */
class CarrierRateCardAuditTest extends TestCase
{
    use RefreshDatabase;

    /**
     * What the seeded card charges for a 3.00 kg GROUND/US base line, in cents.
     * The three carriers are deliberately priced differently.
     *
     * @var array<string, int>
     */
    private const THREE_KG_BASE_CENTS = [
        'UPS' => 1600,
        'FEDEX' => 1750,
        'DHL' => 1900,
    ];

    /**
     * The seeded cap for each carrier's "fuel" accessorial, in cents.
     *
     * @var array<string, int>
     */
    private const FUEL_CAP_CENTS = [
        'UPS' => 1400,
        'FEDEX' => 1600,
        'DHL' => 1800,
    ];

    /**
     * The seeded cap for each carrier's "residential" accessorial, in cents.
     *
     * @var array<string, int>
     */
    private const RESIDENTIAL_CAP_CENTS = [
        'UPS' => 550,
        'FEDEX' => 600,
        'DHL' => 700,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ContractsSeeder::class);
    }

    /**
     * The value object the rules see, built from the carrier's own seeded
     * contract. This is the same path the audit job takes.
     */
    private function contractFor(string $code): ContractData
    {
        $carrier = Carrier::where('code', $code)->firstOrFail();
        $contract = Contract::matchingFor((int) $carrier->id, '2026-02-28');

        $this->assertNotNull($contract, "No contract resolved for {$code}.");

        return ContractData::fromModel($contract, $code);
    }

    /**
     * @param  list<InvoiceLineData>  $lines
     */
    private function context(string $code, array $lines, ContractData $contract): AuditContext
    {
        return new AuditContext($code, $lines, [], $contract);
    }

    /**
     * A line shaped like a CSV import: a billed weight but no linked shipment,
     * so the base-rate comparison has to come from the rate card alone.
     */
    private function line(int $id, string $chargeType, int $amountCents, ?string $billedWeightKg = null): InvoiceLineData
    {
        return new InvoiceLineData(
            id: $id,
            trackingNumber: '1ZCARRIER'.$id,
            chargeType: $chargeType,
            description: null,
            billedWeightKg: $billedWeightKg,
            amountCents: $amountCents,
            shipmentId: null,
        );
    }

    /**
     * @return list<\App\Domain\Audit\Data\FindingData>
     */
    private function baseRateFindings(string $code, int $billedCents): array
    {
        return (new RateOverchargeRule)->evaluate($this->context(
            $code,
            [$this->line(1, 'base', $billedCents, '3.00')],
            $this->contractFor($code),
        ));
    }

    /**
     * @return list<\App\Domain\Audit\Data\FindingData>
     */
    private function surchargeFindings(string $code, string $chargeType, int $billedCents): array
    {
        return (new UnauthorizedSurchargeRule)->evaluate($this->context(
            $code,
            [$this->line(1, $chargeType, $billedCents)],
            $this->contractFor($code),
        ));
    }

    // ---------------------------------------------------------------------
    // Base rates
    // ---------------------------------------------------------------------

    public function test_a_three_kilogram_base_line_is_evaluated_against_the_carriers_own_rate(): void
    {
        foreach (self::THREE_KG_BASE_CENTS as $code => $expected) {
            $findings = $this->baseRateFindings($code, $expected + 500);

            $this->assertCount(1, $findings, "findings for {$code}");
            $this->assertSame('rate_overcharge', $findings[0]->rule);
            $this->assertSame($expected, $findings[0]->expectedCents, "expected rate for {$code}");
            $this->assertSame($expected + 500, $findings[0]->billedCents);
            $this->assertSame(500, $findings[0]->recoverableCents);
        }
    }

    public function test_different_carriers_are_priced_differently_for_the_same_weight(): void
    {
        $expected = [];

        foreach (array_keys(self::THREE_KG_BASE_CENTS) as $code) {
            // Bill well above any band so every carrier produces a finding.
            $expected[$code] = $this->baseRateFindings($code, 10000)[0]->expectedCents;
        }

        $this->assertSame(self::THREE_KG_BASE_CENTS, $expected);
        $this->assertSame(
            count($expected),
            count(array_unique($expected)),
            'each carrier should price 3 kg differently',
        );
    }

    public function test_a_base_line_at_or_below_the_carriers_rate_is_not_flagged(): void
    {
        foreach (self::THREE_KG_BASE_CENTS as $code => $expected) {
            $this->assertSame([], $this->baseRateFindings($code, $expected), "{$code} at rate");
            $this->assertSame([], $this->baseRateFindings($code, $expected - 1), "{$code} below rate");
        }
    }

    // ---------------------------------------------------------------------
    // Surcharge caps
    // ---------------------------------------------------------------------

    public function test_fuel_within_the_cap_is_not_flagged_and_above_it_recovers_only_the_excess(): void
    {
        foreach (self::FUEL_CAP_CENTS as $code => $cap) {
            $this->assertSame([], $this->surchargeFindings($code, 'fuel', $cap), "{$code} fuel at cap");

            $findings = $this->surchargeFindings($code, 'fuel', $cap + 250);

            $this->assertCount(1, $findings, "findings for {$code} fuel over cap");
            $this->assertSame('unauthorized_surcharge', $findings[0]->rule);
            $this->assertSame($cap, $findings[0]->expectedCents, "fuel cap for {$code}");
            $this->assertSame($cap + 250, $findings[0]->billedCents);
            $this->assertSame(250, $findings[0]->recoverableCents);
        }
    }

    public function test_residential_caps_are_enforced_independently_per_carrier(): void
    {
        foreach (self::RESIDENTIAL_CAP_CENTS as $code => $cap) {
            $this->assertSame([], $this->surchargeFindings($code, 'residential', $cap), "{$code} at cap");

            $findings = $this->surchargeFindings($code, 'residential', $cap + 100);

            $this->assertCount(1, $findings, "findings for {$code} residential over cap");
            $this->assertSame($cap, $findings[0]->expectedCents, "residential cap for {$code}");
            $this->assertSame(100, $findings[0]->recoverableCents);
        }
    }

    public function test_demand_is_allowed_only_where_the_contract_defines_it(): void
    {
        // UPS does not allow "demand" at all: the whole billed amount is recoverable.
        $ups = $this->surchargeFindings('UPS', 'demand', 2500);

        $this->assertCount(1, $ups);
        $this->assertSame(0, $ups[0]->expectedCents);
        $this->assertSame(2500, $ups[0]->recoverableCents);

        // FedEx allows it up to its 2000 cap.
        $this->assertSame([], $this->surchargeFindings('FEDEX', 'demand', 2000));
        $fedex = $this->surchargeFindings('FEDEX', 'demand', 2300);
        $this->assertCount(1, $fedex);
        $this->assertSame(2000, $fedex[0]->expectedCents);
        $this->assertSame(300, $fedex[0]->recoverableCents);

        // DHL allows it up to its 2500 cap.
        $this->assertSame([], $this->surchargeFindings('DHL', 'demand', 2500));
        $dhl = $this->surchargeFindings('DHL', 'demand', 2800);
        $this->assertCount(1, $dhl);
        $this->assertSame(2500, $dhl[0]->expectedCents);
        $this->assertSame(300, $dhl[0]->recoverableCents);
    }

    public function test_the_full_engine_prices_each_line_once_without_double_counting(): void
    {
        $engine = new AuditEngine(app(RuleRegistry::class));

        // A FedEx invoice: a base line $2.50 over the 1750 rate and a fuel line
        // $4.00 over the 1600 cap. Only those excesses may be recovered.
        $lines = [
            $this->line(1, 'base', 2000, '3.00'),
            $this->line(2, 'fuel', 2000),
        ];

        $findings = $engine->run($this->context('FEDEX', $lines, $this->contractFor('FEDEX')));

        $this->assertCount(2, $findings);
        $this->assertSame(650, (int) array_sum(array_map(
            fn ($finding) => $finding->recoverableCents,
            $findings,
        )));
    }

    // ---------------------------------------------------------------------
    // Carrier isolation, end to end
    // ---------------------------------------------------------------------

    public function test_an_uploaded_line_is_audited_against_the_invoice_carriers_card(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Isolation Co',
            'slug' => 'isolation-co-'.Str::lower(Str::random(6)),
        ]);
        $user->organizations()->attach($organization->id, ['role' => Role::Admin->value]);

        $this->withoutMiddleware(ValidateCsrfToken::class);

        $csv = implode("\n", [
            'tracking_number,charge_type,description,billed_weight_kg,amount',
            '1ZFDXCARRIER1,base,Ground transportation,3.00,20.00',
        ]);

        $this->actingAs($user, 'sanctum')->post('/api/v1/invoices/upload', [
            'file' => UploadedFile::fake()->createWithContent('invoice.csv', $csv),
            'carrier' => 'FEDEX',
            'invoice_number' => 'FDX-CARRIER-0001',
            'invoice_date' => '2026-02-28',
        ], ['Accept' => 'application/json'])->assertStatus(202);

        $invoice = Invoice::withoutTenancy()
            ->where('invoice_number', 'FDX-CARRIER-0001')
            ->firstOrFail();

        $finding = AuditFinding::withoutTenancy()
            ->where('invoice_id', $invoice->id)
            ->where('rule', 'rate_overcharge')
            ->firstOrFail();

        // FedEx's 3 kg band is $17.50 (UPS's is $16.00): the FedEx card was used.
        $this->assertSame(1750, $finding->expected_cents);
        $this->assertSame(250, $finding->recoverable_cents);
    }
}
