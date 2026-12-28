<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CatalogueApiTest extends TestCase
{
    public function test_catalogue_omits_inactive_records_and_checks_area_input(): void
    {
        Schema::create('cities', function (Blueprint $table) { $table->id(); $table->string('code'); $table->string('name'); $table->string('time_zone'); $table->boolean('is_active'); });
        Schema::create('service_areas', function (Blueprint $table) { $table->id(); $table->unsignedBigInteger('city_id'); $table->string('name'); $table->string('pin'); $table->boolean('is_active'); });
        DB::table('cities')->insert([['id' => 1, 'code' => 'GOA', 'name' => 'Goa', 'time_zone' => 'Asia/Kolkata', 'is_active' => true], ['id' => 2, 'code' => 'OFF', 'name' => 'Inactive', 'time_zone' => 'Asia/Kolkata', 'is_active' => false]]);
        DB::table('service_areas')->insert([['city_id' => 1, 'name' => 'Panaji', 'pin' => '403001', 'is_active' => true], ['city_id' => 1, 'name' => 'Hidden', 'pin' => '403002', 'is_active' => false], ['city_id' => 2, 'name' => 'Hidden city', 'pin' => '403003', 'is_active' => true]]);
        $this->getJson('/api/v1/cities')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'GOA');
        $this->getJson('/api/v1/service-areas?city_id=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.pin', '403001');
        $this->getJson('/api/v1/service-areas?city_id=2')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/service-areas?city_id=1&pin=bad')->assertUnprocessable();
    }
}
