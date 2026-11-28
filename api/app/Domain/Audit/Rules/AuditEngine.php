<?php

namespace App\Domain\Audit\Rules;

use App\Domain\Audit\Data\AuditContext;
use App\Domain\Audit\Data\AuditResult;
use App\Domain\Audit\Data\FindingData;

/**
 * Runs every rule that applies to an invoice's carrier and returns a clean,
 * deterministic list of findings.
 *
 * Findings that are not worth recovering (<= 0 cents) are dropped, and the rest
 * are sorted by (billed line id, rule name) so repeated runs produce a stable
 * order.
 */
class AuditEngine
{
    public function __construct(private readonly RuleRegistry $registry) {}

    /**
     * @return list<FindingData>
     */
    public function run(AuditContext $context): array
    {
        return $this->runWithCoverage($context)->findings;
    }

    /**
     * Run the rules and also report how much of the invoice was compared, so a
     * caller can persist the coverage and the UI can tell "checked, clean" from
     * "nothing was compared".
     */
    public function runWithCoverage(AuditContext $context): AuditResult
    {
        $findings = [];
        $consideredLines = [];
        $rulesEvaluated = 0;

        foreach ($this->registry->rulesFor($context->carrierCode) as $rule) {
            $considered = $rule->considered($context);

            if ($considered !== []) {
                $rulesEvaluated++;

                foreach ($considered as $lineId) {
                    $consideredLines[$lineId] = true;
                }
            }

            foreach ($rule->evaluate($context) as $finding) {
                if ($finding->recoverableCents <= 0) {
                    continue;
                }

                $findings[] = $finding;
            }
        }

        usort($findings, static function (FindingData $a, FindingData $b): int {
            return [$a->invoiceLineId ?? 0, $a->rule] <=> [$b->invoiceLineId ?? 0, $b->rule];
        });

        return new AuditResult(
            findings: $findings,
            linesEvaluated: count($consideredLines),
            rulesEvaluated: $rulesEvaluated,
        );
    }
}
