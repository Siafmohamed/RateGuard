<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Backward-compatible alias for the global standard contracts seeder.
 *
 * The former Opsera-specific rate card is no longer canonical.
 */
class ContractSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ContractsSeeder::class);
    }
}
