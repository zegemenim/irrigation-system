<?php

use App\Livewire\IrrigationDashboard;
use App\Models\SystemSetting;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Models\Valve;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['irrigation.device_token' => null, 'irrigation.max_safe_pressure_bar' => 4.0]);

    foreach (range(1, 4) as $valveNumber) {
        Valve::factory()->create(['valve_number' => $valveNumber, 'is_active' => $valveNumber <= 2]);
    }

    SystemSetting::put('system_mode', 'manual');
});

/**
 * @return array<string, mixed>
 */
function extremePressurePayload(mixed $pressureBar): array
{
    return [
        'pressure_bar' => $pressureBar,
        'inverter_hz' => 45,
        'inverter_status' => 'RUN',
        'inverter_current' => 6,
    ];
}

it('16 barın üstünde bilinen alanlarla durdurma komutu döner ve ölçümü kaydeder', function (int|float|string $pressureBar) {
    $response = $this->postJson('/api/v1/irrigation/sync', extremePressurePayload($pressureBar))->assertOk();

    expect($response->getContent())->toBe(
        '{"status":"success","command":"FORCE_STOP","mode":"safe-stop","target_hz":0,"set_valves":[false,false,false,false],'
        .'"safety":{"max_pressure_bar":4,"emergency_stop":false,"pressure_shutdown":true,"shutdown_reason":"pressure_limit"},"active_schedule":null}'
    );
    expect(TelemetryLog::query()->sole()->pressure_bar)->toBe((float) $pressureBar)
        ->and(Valve::query()->where('is_active', true)->count())->toBe(0);
})->with([16.01, 16.1, 25, 100, 9999, '17.5']);

it('sınır 16 bar veya üstüne ayarlanmış olsa da 16 barın üstünde durdurur', function (float $limit) {
    SystemSetting::put('max_safe_pressure_bar', $limit);

    $this->postJson('/api/v1/irrigation/sync', extremePressurePayload(16))
        ->assertOk()
        ->assertJsonPath('command', 'RUN_SEQUENCE');

    $this->postJson('/api/v1/irrigation/sync', extremePressurePayload(16.01))
        ->assertOk()
        ->assertJsonPath('command', 'FORCE_STOP');
})->with([16.0, 20.0]);

it('16 bar üstü ölçümden sonra düşük basınçta da kapalı kalır', function () {
    $this->postJson('/api/v1/irrigation/sync', extremePressurePayload(17))->assertOk();
    $this->postJson('/api/v1/irrigation/sync', extremePressurePayload(17))->assertOk();
    $this->postJson('/api/v1/irrigation/sync', extremePressurePayload(2))
        ->assertOk()
        ->assertJsonPath('command', 'FORCE_STOP');

    $this->actingAs(User::factory()->create());
    Livewire::test(IrrigationDashboard::class)->assertSee('Ölçülen basınç 17.00 bar');
});

it('tahliye modunda 16 barın üstünde motoru durdurur, tahliye vanasını açık tutar', function () {
    Valve::query()->update(['is_active' => false]);
    Valve::query()->where('valve_number', 4)->update(['is_active' => true]);
    SystemSetting::put('drain_mode', true);

    $this->postJson('/api/v1/irrigation/sync', extremePressurePayload(17))
        ->assertOk()
        ->assertJsonPath('mode', 'drain')
        ->assertJsonPath('target_hz', 0)
        ->assertJsonPath('set_valves', [false, false, false, true]);
});

it('sayı olmayan veya negatif basıncı yine 422 ile reddeder', function (mixed $pressureBar) {
    $this->postJson('/api/v1/irrigation/sync', extremePressurePayload($pressureBar))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('pressure_bar');
})->with([[-0.1], [null], ['yüksek']]);
