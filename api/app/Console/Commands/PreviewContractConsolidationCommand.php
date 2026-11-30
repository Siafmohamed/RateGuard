<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PreviewContractConsolidationCommand extends Command
{
    protected $signature = 'contracts:consolidation-preview';

    protected $description = 'Preview global contract consolidation without changing database rows.';

    public function handle(): int
    {
        $rows = [];

        $carriers = DB::table('carriers')
            ->join('contracts', 'contracts.carrier_id', '=', 'carriers.id')
            ->select('carriers.id', 'carriers.code')
            ->distinct()
            ->orderBy('carriers.id')
            ->get();

        foreach ($carriers as $carrier) {
            $contracts = DB::table('contracts')
                ->where('carrier_id', $carrier->id)
                ->orderByRaw("CASE WHEN name LIKE '% Default' THEN 0 WHEN name LIKE '%Opsera%' THEN 1 ELSE 2 END")
                ->orderBy('id')
                ->get();

            $keeper = $contracts->first();
            $deleteIds = $contracts->skip(1)->pluck('id')->all();
            $invoices = $deleteIds === []
                ? 0
                : DB::table('invoices')->whereIn('contract_id', $deleteIds)->count();
            $shipments = $deleteIds === []
                ? 0
                : DB::table('shipments')->whereIn('contract_id', $deleteIds)->count();
            $deleteContracts = $contracts->skip(1)
                ->map(fn ($contract) => ['id' => $contract->id, 'name' => $contract->name])
                ->values()
                ->all();

            $summary = [
                'carrier_id' => $carrier->id,
                'carrier_code' => $carrier->code,
                'keeper_contract_id' => $keeper?->id,
                'keeper_contract_name' => $keeper?->name,
                'delete_contracts' => $deleteContracts,
                'invoices_to_repoint' => $invoices,
                'shipments_to_repoint' => $shipments,
            ];

            Log::notice('Global contract consolidation preview', $summary);

            $rows[] = [
                $carrier->code,
                $keeper?->id ?? '-',
                $keeper?->name ?? '-',
                count($deleteIds),
                $invoices,
                $shipments,
                $deleteContracts === []
                    ? '-'
                    : implode(', ', array_map(
                        fn (array $contract) => "{$contract['id']}: {$contract['name']}",
                        $deleteContracts,
                    )),
            ];
        }

        if ($rows === []) {
            $this->info('No carrier contracts found; no consolidation changes are planned.');

            return self::SUCCESS;
        }

        $this->table(
            ['Carrier', 'Keep ID', 'Keep Contract', 'Delete Count', 'Invoices to Repoint', 'Shipments to Repoint', 'Delete Contracts (ID: Name)'],
            $rows,
        );
        $this->warn('Preview only: no database rows were changed.');

        return self::SUCCESS;
    }
}
