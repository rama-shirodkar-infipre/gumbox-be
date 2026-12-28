<?php

namespace Database\Seeders;

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (DB::table('cities')->exists() || DB::table('roles')->exists()) {
            throw new \RuntimeException('Pilot seed requires empty catalogue and role tables.');
        }
        $sql = file_get_contents(database_path('seeders/pilot_catalogue.sql'));
        DB::transaction(function () use ($sql): void {
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                DB::unprepared($statement);
            }
        });
        if (DB::getDriverName() === 'mysql') {
            $this->call(PricingSeeder::class);
        }
    }
}
