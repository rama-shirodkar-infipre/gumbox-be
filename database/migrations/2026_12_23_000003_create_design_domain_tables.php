<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Keep the physical constraints in the supplied MySQL schema. The
        // identity/catalogue/audit tables are created by earlier migrations.
        $sql = file_get_contents(database_path('schema/gumbox_domain_tables.sql'));
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            DB::unprepared($statement);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        foreach (array_reverse([
            'vendors','vendor_members','vendor_payout_accounts','vendor_documents',
            'vendor_reviews','vendor_coverage','vendor_services','vendor_rate_requests',
            'vendor_resources','vendor_hours','vendor_blackouts','plan_prices',
            'payment_policies','bookings','booking_events','booking_extras',
            'booking_ratings','subscription_orders','subscription_terms',
            'payment_intents','payment_attempts','payment_receipts','gateway_events',
            'refunds','settlement_batches','settlement_items','outbox_events',
            'notifications','idempotency_keys',
        ]) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
