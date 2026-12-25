<?php

use App\Livewire\IrrigationDashboard;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Valve;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create());

    foreach (range(1, 4) as $valveNumber) {
        Valve::factory()->create(['valve_number' => $valveNumber]);
    }

    SystemSetting::put('max_safe_pressure_bar', 4);
    SystemSetting::put('default_target_hz', 50);
    SystemSetting::put('manual_target_hz', 45);
});

it('yenileme ve diğer düğmeler kaydedilmemiş ayarları silmez', function (string $field, int|float $value) {
    Livewire::test(IrrigationDashboard::class)
        ->set($field, $value)
        ->call('refreshDashboard')
        ->assertSet($field, $value)
        ->call('toggleSystemMode')
        ->assertSet($field, $value)
        ->call('refreshDashboard')
        ->assertSet($field, $value)
        ->assertSee('Kaydedilmemiş değişiklik var');
})->with([
    ['max_safe_pressure_bar', 5.5],
    ['default_target_hz', 41.5],
    ['manual_target_hz', 0],
    ['drain_valve_id', 3],
]);

it('kaydedilmemiş değer ne ekrandaki sınırı ne cihaza giden sınırı değiştirir', function () {
    config(['irrigation.device_token' => null]);

    Livewire::test(IrrigationDashboard::class)
        ->set('max_safe_pressure_bar', 9.5)
        ->call('refreshDashboard')
        ->assertSee('limit 4.0')
        ->assertDontSee('limit 9.5');

    $this->postJson('/api/v1/irrigation/sync', [
        'pressure_bar' => 5,
        'inverter_hz' => 45,
        'inverter_status' => 'RUN',
        'inverter_current' => 6,
    ])->assertOk()->assertJsonPath('command', 'FORCE_STOP')->assertJsonPath('safety.max_pressure_bar', 4);
});

it('yazılan metni sayıya çevirip geri göndermez', function (string $typed) {
    Livewire::test(IrrigationDashboard::class)
        ->set('max_safe_pressure_bar', $typed)
        ->call('refreshDashboard')
        ->assertSet('max_safe_pressure_bar', $typed, strict: true);
})->with(['5.', '5.50', '05']);

it('kaydedince değeri yazar ve uyarıyı kaldırır', function () {
    Livewire::test(IrrigationDashboard::class)
        ->set('max_safe_pressure_bar', 5.5)
        ->call('refreshDashboard')
        ->call('saveAutomationSettings')
        ->assertHasNoErrors()
        ->assertSet('max_safe_pressure_bar', 5.5)
        ->assertDontSee('Kaydedilmemiş değişiklik var')
        ->assertSee('limit 5.5');

    expect(SystemSetting::floatValue('max_safe_pressure_bar', 0))->toBe(5.5);
});

it('dokunulmamış alanlarda başka yerde kaydedilen yeni değeri gösterir ve geri ezmez', function () {
    $dashboard = Livewire::test(IrrigationDashboard::class)->set('manual_target_hz', 40);

    SystemSetting::put('max_safe_pressure_bar', 3);

    $dashboard->call('refreshDashboard')
        ->assertSet('max_safe_pressure_bar', 3.0)
        ->assertSet('manual_target_hz', 40.0)
        ->call('saveAutomationSettings');

    expect(SystemSetting::floatValue('max_safe_pressure_bar', 0))->toBe(3.0)
        ->and(SystemSetting::floatValue('manual_target_hz', 0))->toBe(40.0);
});

it('tahliye, formda seçilip kaydedilmemiş vanayı değil kayıtlı vanayı açar', function () {
    $savedValve = Valve::query()->where('valve_number', 4)->sole();
    $unsavedValve = Valve::query()->where('valve_number', 1)->sole();
    SystemSetting::put('drain_valve_id', $savedValve->id);

    Livewire::test(IrrigationDashboard::class)
        ->set('drain_valve_id', $unsavedValve->id)
        ->call('refreshDashboard')
        ->call('toggleDrainMode');

    expect(Valve::query()->where('is_active', true)->pluck('id')->all())->toBe([$savedValve->id]);
});

it('boşaltılan alan yenilemelerde boş kalır ve boş olarak kaydedilmez', function (string $field) {
    Livewire::test(IrrigationDashboard::class)
        ->set($field, '')
        ->call('refreshDashboard')
        ->call('refreshDashboard')
        ->assertOk()
        ->assertSet($field, '', strict: true)
        ->call('saveAutomationSettings')
        ->assertHasErrors([$field => 'required']);

    expect(SystemSetting::floatValue('max_safe_pressure_bar', 0))->toBe(4.0);
})->with(['max_safe_pressure_bar', 'default_target_hz', 'manual_target_hz']);
