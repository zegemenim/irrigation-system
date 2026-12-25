<?php

use App\Livewire\IrrigationDashboard;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Valve;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['irrigation.device_token' => null, 'irrigation.max_safe_pressure_bar' => 4.0]);
    $this->actingAs(User::factory()->create());

    foreach (range(1, 4) as $valveNumber) {
        Valve::factory()->create(['valve_number' => $valveNumber]);
    }

    SystemSetting::put('drain_valve_id', Valve::query()->where('valve_number', 4)->value('id'));
});

function expectDeviceState(string $mode, int $targetHz, array $setValves, float $pressureBar = 2): void
{
    test()->postJson('/api/v1/irrigation/sync', [
        'pressure_bar' => $pressureBar,
        'inverter_hz' => 0,
        'inverter_status' => 'STOP',
        'inverter_current' => 0,
    ])
        ->assertOk()
        ->assertJsonPath('mode', $mode)
        ->assertJsonPath('target_hz', $targetHz)
        ->assertJsonPath('set_valves', $setValves);
}

it('tahliye sürerken vana ayarı değişse de bitince tüm vanalar kapanır ve pompa çalışmaz', function (?int $newValveNumber) {
    $dashboard = Livewire::test(IrrigationDashboard::class)->call('toggleDrainMode');
    expectDeviceState('drain', 0, [false, false, false, true]);

    $dashboard
        ->set('drain_valve_id', $newValveNumber === null ? null : Valve::query()->where('valve_number', $newValveNumber)->value('id'))
        ->call('saveAutomationSettings')
        ->assertHasNoErrors();
    expectDeviceState('drain', 0, [false, false, false, true]);

    $dashboard->call('toggleDrainMode')->assertSet('drain_mode', false);
    expectDeviceState('manual', 0, [false, false, false, false]);
})->with([
    'başka vana seçildi' => [3],
    'vana seçimi kaldırıldı' => [null],
    'ayar değişmedi' => [4],
]);

it('vanalar kapanmadan tahliye modu kapatılmaz', function () {
    $dashboard = Livewire::test(IrrigationDashboard::class)->call('toggleDrainMode');
    $openValvesWhenDrainEnded = null;

    SystemSetting::updating(function (SystemSetting $setting) use (&$openValvesWhenDrainEnded): void {
        if ($setting->key === 'drain_mode') {
            $openValvesWhenDrainEnded = Valve::query()->where('is_active', true)->count();
        }
    });

    $dashboard->call('toggleDrainMode');

    expect($openValvesWhenDrainEnded)->toBe(0);
});

it('vana seçilmeden tahliye başlatılmaz', function () {
    SystemSetting::put('drain_valve_id', '');

    Livewire::test(IrrigationDashboard::class)
        ->call('toggleDrainMode')
        ->assertSet('drain_mode', false)
        ->assertSet('notice_tone', 'warning');
});

it('tahliye açıkken 16 bar aşılınca vana açık, motor kapalı kalır', function () {
    Livewire::test(IrrigationDashboard::class)->call('toggleDrainMode');

    expectDeviceState('drain', 0, [false, false, false, true], pressureBar: 17);
});
