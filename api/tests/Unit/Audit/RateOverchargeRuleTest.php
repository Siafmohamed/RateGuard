<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\Data\AuditContext;
use App\Domain\Audit\Data\ContractData;
use App\Domain\Audit\Data\InvoiceLineData;
use App\Domain\Audit\Data\RateData;
use App\Domain\Audit\Rules\RateOverchargeRule;
use Tests\TestCase;

/**
 * RateOverchargeRule prices a base line at the contract's rate for the billed
 * weight. It is the rule that works for a plain CSV upload, where there is no
 * shipment to derive an expected weight from.
 */
class RateOverchargeRuleTest extends TestCase
{
    private RateOverchargeRule $rule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rule = new RateOverchargeRule;
    }

    /**
     * A UPS GROUND rate card: weight bands only, integers in cents.
     *
     * @return list<RateData>
     */
    private function bands(): array
    {
        return [
            new RateData('GROUND', 'US', '0.00', '1.00', 950, null),
            new RateData('GROUND', 'US', '1.01', '5.00', 1450, null),
            new RateData('GROUND', 'US', '5.01', '10.00', 2150, null),
            new RateData('GROUND', 'US', '10.01', '25.00', 3400, null),
        ];
    }

    /**
     * @param  list<RateData>|null  $rates
     */
    private function contract(?array $rates = null): ContractData
    {
        return new ContractData(
            id: 1,
            carrierCode: 'UPS',
            dimDivisor: 5000,
            rates: $rates ?? $this->bands(),
            allowedChargeTypes: ['fuel', 'residential'],
        );
    }

    /**
     * @param  list<InvoiceLineData>  $lines
     */
    private function context(array $lines, ?ContractData $contract): AuditContext
    {
        return new AuditContext('UPS', $lines, [], $contract);
    }

    /**
     * A billed line with no linked shipment - the shape a CSV upload produces.
     */
    private function line(
        int $id,
        ?string $billedWeightKg,
        int $amountCents,
        string $chargeType = 'base',
        ?int $shipmentId = null,
    ): InvoiceLineData {
        return new InvoiceLineData(
            id: $id,
            trackingNumber: '1ZTEST0001',
            chargeType: $chargeType,
            description: null,
            billedWeightKg: $billedWeightKg,
            amountCents: $amountCents,
            shipmentId: $shipmentId,
        );
    }

    public function test_a_base_line_above_the_contract_rate_is_flagged(): void
    {
        // 3.00 kg prices in the 1.01-5.00 band at 1450; billing 2500 overshoots
        // it by 1050.
        $findings = $this->rule->evaluate($this->context(
            [$this->line(10, '3.00', 2500)],
            $this->contract(),
        ));

        $this->assertCount(1, $findings);

        $finding = $findings[0];

        $this->assertSame('rate_overcharge', $finding->rule);
        $this->assertSame(10, $finding->invoiceLineId);
        $this->assertSame(1450, $finding->expectedCents);
        $this->assertSame(2500, $finding->billedCents);
        $this->assertSame(1050, $finding->recoverableCents);
        $this->assertSame('3.00', $finding->details['billed_weight_kg']);
        $this->assertSame(1450, $finding->details['contract_rate_cents']);
    }

    public function test_a_base_line_equal_to_the_contract_rate_is_not_flagged(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(10, '3.00', 1450)],
            $this->contract(),
        ));

        $this->assertSame([], $findings);
    }

    public function test_a_base_line_below_the_contract_rate_is_not_flagged(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(10, '3.00', 1000)],
            $this->contract(),
        ));

        $this->assertSame([], $findings);
    }

    public function test_the_billed_weight_selects_the_rate_band(): void
    {
        // 12.00 kg sits in the 10.01-25.00 band at 3400.
        $findings = $this->rule->evaluate($this->context(
            [$this->line(10, '12.00', 5000)],
            $this->contract(),
        ));

        $this->assertCount(1, $findings);
        $this->assertSame(3400, $findings[0]->expectedCents);
        $this->assertSame(1600, $findings[0]->recoverableCents);
    }

    public function test_only_base_charge_types_are_priced(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [
                $this->line(1, '3.00', 9000, chargeType: 'fuel'),
                $this->line(2, '3.00', 9000, chargeType: 'residential'),
                $this->line(3, '3.00', 9000, chargeType: 'dim_weight_adjustment'),
                $this->line(4, '3.00', 9000, chargeType: 'other'),
            ],
            $this->contract(),
        ));

        $this->assertSame([], $findings);
    }

    public function test_a_base_line_without_a_billed_weight_is_ignored(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(10, null, 9000)],
            $this->contract(),
        ));

        $this->assertSame([], $findings);
    }

    public function test_a_base_line_linked_to_a_shipment_defers_to_the_weight_rule(): void
    {
        // When the shipment is known, DimensionalWeightRule judges the line
        // against the dimensionally-justified weight, so this rule stays out.
        $findings = $this->rule->evaluate($this->context(
            [$this->line(10, '3.00', 9000, shipmentId: 1)],
            $this->contract(),
        ));

        $this->assertSame([], $findings);
    }

    public function test_a_weight_with_no_matching_band_is_ignored(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(10, '30.00', 9000)],
            $this->contract(),
        ));

        $this->assertSame([], $findings);
    }

    public function test_a_contract_that_only_carries_surcharges_has_no_base_rate(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(10, '3.00', 9000)],
            $this->contract(rates: [new RateData('GROUND', null, null, null, 1200, 'fuel')]),
        ));

        $this->assertSame([], $findings);
    }

    public function test_without_a_contract_the_rule_stays_silent(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(10, '3.00', 9000)],
            null,
        ));

        $this->assertSame([], $findings);
    }

    public function test_every_overcharged_base_line_is_flagged_independently(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [
                // 0.50 kg band 950, billed 1500 => 550 recoverable.
                $this->line(1, '0.50', 1500),
                // 3.00 kg band 1450, billed 2500 => 1050 recoverable.
                $this->line(2, '3.00', 2500),
                // 7.00 kg band 2150, billed 2150 => not overcharged.
                $this->line(3, '7.00', 2150),
            ],
            $this->contract(),
        ));

        $this->assertCount(2, $findings);
        $this->assertSame(1600, array_sum(array_map(
            fn ($finding) => $finding->recoverableCents,
            $findings,
        )));
    }
}
