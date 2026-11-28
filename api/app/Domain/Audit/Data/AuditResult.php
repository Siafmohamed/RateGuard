<?php

namespace App\Domain\Audit\Data;

/**
 * The outcome of one audit run: the findings worth persisting plus how much of
 * the invoice the engine actually managed to compare.
 *
 * Coverage is what lets the UI tell a genuine "no overcharges" apart from
 * "nothing was compared" - a silent zero is the worst failure for an audit tool.
 */
final readonly class AuditResult
{
    /**
     * @param  list<FindingData>  $findings
     * @param  int  $linesEvaluated  lines at least one rule had enough data to judge
     * @param  int  $rulesEvaluated  rules that judged at least one line
     */
    public function __construct(
        public array $findings,
        public int $linesEvaluated,
        public int $rulesEvaluated,
    ) {}
}
