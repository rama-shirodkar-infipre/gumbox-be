<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use App\Models\User;
use App\Services\GatewayEventProcessor;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('gumbox:process-gateway-events {--limit=50}', function (GatewayEventProcessor $processor) {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
    if ($limit === false || $limit < 1 || $limit > 500) { $this->error('Limit must be between 1 and 500.'); return 1; }
    if (DB::getDriverName() !== 'mysql') { $this->error('The gateway inbox requires MySQL.'); return 1; }
    $counts = $processor->processDue($limit);
    $this->info(sprintf('Processed: %d; retry: %d; review: %d', $counts['processed'], $counts['retry'], $counts['review']));
    return 0;
})->purpose('Apply verified payment gateway events from the durable inbox');

Schedule::command('gumbox:process-gateway-events')->everyMinute()->withoutOverlapping();

Artisan::command('gumbox:staging-staff', function () {
    if (!app()->environment(['local', 'staging'])) { $this->error('This command is limited to local and staging environments.'); return 1; }
    foreach (['cities', 'roles', 'user_roles', 'staff_city_scopes', 'audit_events'] as $table) {
        if (!Schema::hasTable($table)) {
            $this->error('Gumbox database tables are missing. Configure an empty Gumbox database, then run php artisan migrate and php artisan db:seed.');
            return 1;
        }
    }
    if (!Schema::hasColumns('users', ['public_id', 'display_name', 'password_hash', 'status'])) {
        $this->error('The users table belongs to the Laravel starter and is incompatible with Gumbox. Configure a separate empty Gumbox database; do not reset an existing database.');
        return 1;
    }
    $cities = DB::table('cities')->where('is_active', true)->orderBy('id')->pluck('name', 'id')->all();
    if (!$cities || !DB::table('roles')->where('code', 'OPERATIONS')->exists()) { $this->error('Pilot roles or cities are missing. Run php artisan db:seed on the empty Gumbox database.'); return 1; }
    $name = trim((string) $this->ask('Staff display name'));
    $email = mb_strtolower(trim((string) $this->ask('Staff email')));
    $password = (string) $this->secret('Password (12–128 characters)');
    $role = $this->choice('Staff role', ['OPERATIONS', 'SUPPORT', 'VERIFIER', 'FINANCE_MAKER', 'FINANCE_APPROVER', 'SUPER_ADMIN']);
    foreach ($cities as $id => $city) { $this->line("  {$id}: {$city}"); }
    $cityChoice = trim((string) $this->ask('City ID'));
    if (!ctype_digit($cityChoice) || !array_key_exists((int) $cityChoice, $cities)) { $this->error('Choose an active city ID from the list.'); return 1; }
    $cityId = (int) $cityChoice;
    $validator = Validator::make(compact('name', 'email', 'password'), ['name' => 'required|string|min:2|max:80', 'email' => 'required|email|max:254|unique:users,email', 'password' => 'required|string|min:12|max:128']);
    if ($validator->fails()) { foreach ($validator->errors()->all() as $error) { $this->error($error); } return 1; }
    DB::transaction(function () use ($name, $email, $password, $role, $cityId) {
        $user = User::create(['public_id' => (string) Str::ulid(), 'display_name' => $name, 'email' => $email, 'password_hash' => $password, 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_code' => $role]);
        DB::table('staff_city_scopes')->insert(['user_id' => $user->id, 'city_id' => $cityId]);
        DB::table('audit_events')->insert(['actor_user_id' => null, 'city_id' => $cityId, 'entity_type' => 'user', 'entity_id' => $user->public_id, 'action_code' => 'STAGING_STAFF_CREATED', 'request_id' => (string) Str::uuid(), 'redacted_change_json' => json_encode(['role' => $role])]);
    });
    $this->info('Staging staff account created.');
    return 0;
})->purpose('Create a local or staging staff login interactively');
