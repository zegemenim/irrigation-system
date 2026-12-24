<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(fn () => config(['irrigation.device_token' => 'rate-limit-token']));

function syncIrrigationDevice(): TestResponse
{
    return test()->postJson('/api/v1/irrigation/sync', [
        'pressure_bar' => 2,
        'inverter_hz' => 45,
        'inverter_status' => 'RUN',
        'inverter_current' => 6,
    ], ['X-Device-Token' => 'rate-limit-token']);
}

it('panel ve diğer cihaz istekleri sulama cihazının sınırını tüketmez', function () {
    foreach (range(1, 60) as $attempt) {
        $this->getJson('/api/chart-data')->assertOk();
    }

    $this->getJson('/api/chart-data')->assertTooManyRequests();
    $this->postJson('/api/wind-data', ['wind_speed' => 1])->assertTooManyRequests();

    syncIrrigationDevice()->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
});

it('sulama cihazının kendi sınırı dakikada 60 istek kalır ve panelleri etkilemez', function () {
    foreach (range(1, 60) as $attempt) {
        syncIrrigationDevice()->assertOk();
    }

    syncIrrigationDevice()->assertTooManyRequests();
    $this->getJson('/api/chart-data')->assertOk();
});
