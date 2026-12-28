<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cities', function (Blueprint $t) { $t->id(); $t->string('code', 24)->unique(); $t->string('name', 80); $t->string('time_zone', 64)->default('Asia/Kolkata'); $t->boolean('is_active')->default(true); });
        Schema::create('service_areas', function (Blueprint $t) { $t->id(); $t->foreignId('city_id')->constrained('cities'); $t->string('name', 80); $t->char('pin', 6); $t->boolean('is_active')->default(true); $t->unique(['city_id', 'pin']); });
        Schema::create('roles', function (Blueprint $t) { $t->string('code', 32)->primary(); $t->string('name', 80); });
        Schema::create('user_roles', function (Blueprint $t) { $t->foreignId('user_id')->constrained('users'); $t->string('role_code', 32); $t->foreign('role_code')->references('code')->on('roles'); $t->primary(['user_id', 'role_code']); });
        Schema::create('staff_city_scopes', function (Blueprint $t) { $t->foreignId('user_id')->constrained('users'); $t->foreignId('city_id')->constrained('cities'); $t->primary(['user_id', 'city_id']); });
        Schema::create('customer_profiles', function (Blueprint $t) { $t->foreignId('user_id')->primary()->constrained('users'); $t->foreignId('default_city_id')->constrained('cities'); $t->boolean('notification_opt_in')->default(false); });
        Schema::create('customer_addresses', function (Blueprint $t) { $t->id(); $t->foreignId('customer_user_id')->constrained('customer_profiles', 'user_id'); $t->foreignId('area_id')->constrained('service_areas'); $t->string('label', 40); $t->string('address_line', 140); $t->enum('property_type', ['HOME', 'APARTMENT', 'OFFICE', 'SHOP']); $t->string('landmark', 100)->nullable(); $t->string('contact_name', 80)->nullable(); $t->string('contact_mobile', 16); $t->string('access_notes', 140)->nullable(); $t->boolean('is_active')->default(true); $t->timestamp('created_at', 6)->useCurrent(); $t->index(['customer_user_id', 'is_active']); });
        Schema::create('categories', function (Blueprint $t) { $t->id(); $t->string('code', 40)->unique(); $t->string('name', 80); $t->unsignedSmallInteger('sort_order')->default(0); $t->boolean('is_active')->default(true); });
        Schema::create('services', function (Blueprint $t) { $t->id(); $t->foreignId('category_id')->constrained('categories'); $t->string('code', 40)->unique(); $t->string('name', 100); $t->string('description', 500); $t->unsignedSmallInteger('duration_minutes'); $t->unsignedSmallInteger('buffer_minutes')->default(15); $t->boolean('allow_immediate')->default(true); $t->boolean('is_active')->default(true); });
        Schema::create('service_prices', function (Blueprint $t) { $t->id(); $t->foreignId('service_id')->constrained('services'); $t->foreignId('city_id')->constrained('cities'); $t->enum('tier', ['REGULAR','PREMIUM']); $t->unsignedInteger('amount_minor'); $t->dateTime('effective_from', 6); $t->foreignId('created_by')->nullable()->constrained('users'); $t->unique(['service_id','city_id','tier','effective_from']); });
        Schema::create('audit_events', function (Blueprint $t) { $t->id(); $t->foreignId('actor_user_id')->nullable()->constrained('users'); $t->foreignId('city_id')->nullable()->constrained('cities'); $t->string('entity_type', 40); $t->string('entity_id', 48); $t->string('action_code', 48); $t->uuid('request_id'); $t->json('redacted_change_json')->nullable(); $t->timestamp('created_at', 6)->useCurrent(); $t->index(['entity_type','entity_id','id']); $t->index('request_id'); });
    }
    public function down(): void
    {
        foreach (['audit_events','service_prices','services','categories','customer_addresses','customer_profiles','staff_city_scopes','user_roles','roles','service_areas','cities'] as $table) { Schema::dropIfExists($table); }
    }
};
