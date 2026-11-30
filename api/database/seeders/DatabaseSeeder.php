<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * The WithoutModelEvents trait is deliberately NOT used here: the tenancy
     * tenant-owned model events fill organization_id, so model events must stay
     * enabled while seeding.
     */
    public function run(): void
    {
        $this->call([
            ContractsSeeder::class,
            DemoDataSeeder::class,
        ]);
    }
}
