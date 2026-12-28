<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PricingSeeder extends Seeder
{
    public function run(): void
    {
        $effective = '2026-01-01 00:00:00';
        $prices = [
            ['CUSTOMER_FREE', 0, 0],
            ['CUSTOMER_PLUS', 1, 14900], ['CUSTOMER_PLUS', 12, 79900],
            ['PRO_REGULAR', 1, 19900], ['PRO_REGULAR', 3, 54900], ['PRO_REGULAR', 12, 189900],
            ['PRO_PREMIUM', 1, 39900], ['PRO_PREMIUM', 3, 109900], ['PRO_PREMIUM', 12, 369900],
            ['AGENCY_REGULAR', 1, 39900], ['AGENCY_REGULAR', 3, 109900], ['AGENCY_REGULAR', 12, 369900],
            ['AGENCY_PREMIUM', 1, 69900], ['AGENCY_PREMIUM', 3, 189900], ['AGENCY_PREMIUM', 12, 649900],
        ];
        foreach ($prices as [$code, $months, $amount]) {
            DB::table('plan_prices')->updateOrInsert(
                ['plan_code' => $code, 'term_months' => $months, 'effective_from' => $effective],
                ['amount_minor' => $amount, 'discount_minor' => 0, 'is_enabled' => true]
            );
        }
        foreach (DB::table('cities')->pluck('id') as $cityId) {
            DB::table('payment_policies')->updateOrInsert(
                ['city_id' => $cityId, 'effective_from' => $effective],
                ['collection_mode' => 'PLATFORM', 'commission_bps' => 0]
            );
        }
    }
}
