<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\Data\AuditContext;
use App\Domain\Audit\Data\ContractData;
use App\Domain\Audit\Data\InvoiceLineData;
use App\Domain\Audit\Rules\UnauthorizedSurchargeRule;
use Tests\TestCase;

class UnauthorizedSurchargeRuleTest extends TestCase
{
    private UnauthorizedSurchargeRule $rule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rule = new UnauthorizedSurchargeRule;
    }

    /**
     * A contract that carries a rate line for each allowed charge type. The
     * values in $caps are what a line may be billed up to (integer cents); a
     * charge type allowed without a cap has no number to compare against.
     *
     * @param  list<string>  $allowedChargeTypes
     * @param  array<string, int>  $caps
     */
    private function contract(array $allowedChargeTypes, array $caps = []): ContractData
    {
        return new ContractData(
            id: 1,
            carrierCode: 'UPS',
            dimDivisor: 5000,
            rates: [],
            allowedChargeTypes: $allowedChargeTypes,
            surchargeCaps: $caps,
        );
    }

    /**
     * @param  list<InvoiceLineData>  $lines
     */
    private function context(array $lines, ?ContractData $contract): AuditContext
    {
        return new AuditContext('UPS', $lines, [], $contract);
    }

    private function line(int $id, string $chargeType, int $amountCents): InvoiceLineData
    {
        return new InvoiceLineData(
            id: $id,
            trackingNumber: '1ZTEST0001',
            chargeType: $chargeType,
            description: null,
            billedWeightKg: null,
            amountCents: $amountCents,
            shipmentId: null,
        );
    }

    public function test_a_surcharge_the_contract_allows_within_its_cap_is_not_flagged(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(1, 'fuel', 186)],
            $this->contract(['fuel', 'residential'], ['fuel' => 1400, 'residential' => 550]),
        ));

        $this->assertSame([], $findings);
    }

    public function test_a_surcharge_billed_exactly_at_its_cap_is_not_flagged(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(4, 'fuel', 1400)],
            $this->contract(['fuel'], ['fuel' => 1400]),
        ));

        $this->assertSame([], $findings);
    }

    public function test_a_surcharge_billed_above_its_cap_recovers_only_the_excess(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(4, 'fuel', 1750)],
            $this->contract(['fuel'], ['fuel' => 1400]),
        ));

        $this->assertCount(1, $findings);

        $finding = $findings[0];

        $this->assertSame('unauthorized_surcharge', $finding->rule);
        $this->assertSame(4, $finding->invoiceLineId);
        // Not the whole line: only what was billed above the contracted cap.
        $this->assertSame(1400, $finding->expectedCents);
        $this->assertSame(1750, $finding->billedCents);
        $this->assertSame(350, $finding->recoverableCents);
        $this->assertSame(1400, $finding->details['cap_cents']);
        $this->assertSame('surcharge billed above the contract cap', $finding->details['reason']);
    }

    public function test_an_allowed_surcharge_without_a_recorded_cap_is_not_flagged(): void
    {
        // The contract allows the charge but the card records no cap, so there
        // is no number to compare the billed amount against.
        $findings = $this->rule->evaluate($this->context(
            [$this->line(4, 'fuel', 9999)],
            $this->contract(['fuel']),
        ));

        $this->assertSame([], $findings);
    }

    public function test_an_over_cap_surcharge_and_a_disallowed_one_are_flagged_independently(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [
                // Allowed, but 100 over its 1400 cap.
                $this->line(1, 'fuel', 1500),
                // Not allowed at all, so the whole amount is recoverable.
                $this->line(2, 'demand', 1250),
            ],
            $this->contract(['fuel'], ['fuel' => 1400]),
        ));

        $this->assertCount(2, $findings);
        // 100 excess + 1250 disallowed, with no line counted twice.
        $this->assertSame(1350, array_sum(array_map(
            fn ($finding) => $finding->recoverableCents,
            $findings,
        )));
    }

    public function test_a_surcharge_the_contract_does_not_allow_is_fully_recoverable(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(7, 'demand', 1250)],
            $this->contract(['fuel', 'residential']),
        ));

        $this->assertCount(1, $findings);

        $finding = $findings[0];

        $this->assertSame('unauthorized_surcharge', $finding->rule);
        $this->assertSame(7, $finding->invoiceLineId);
        $this->assertSame(0, $finding->expectedCents);
        $this->assertSame(1250, $finding->billedCents);
        $this->assertSame(1250, $finding->recoverableCents);
        $this->assertSame(['fuel', 'residential'], $finding->details['allowed_charge_types']);
    }

    public function test_without_a_contract_the_rule_stays_silent(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [$this->line(7, 'demand', 1250)],
            null,
        ));

        $this->assertSame([], $findings);
    }

    public function test_charge_types_that_are_not_known_surcharges_are_ignored(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [
                $this->line(1, 'base', 1500),
                $this->line(2, 'dim_weight_adjustment', 900),
                $this->line(3, 'other', 100),
            ],
            $this->contract(['fuel', 'residential']),
        ));

        $this->assertSame([], $findings);
    }

    public function test_every_disallowed_surcharge_line_is_flagged(): void
    {
        $findings = $this->rule->evaluate($this->context(
            [
                $this->line(1, 'demand', 1250),
                $this->line(2, 'demand', 1250),
                $this->line(3, 'fuel', 186),
            ],
            $this->contract(['fuel']),
        ));

        $this->assertCount(2, $findings);
        $this->assertSame(2500, array_sum(array_map(
            fn ($finding) => $finding->recoverableCents,
            $findings,
        )));
    }
}
