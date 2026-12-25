<?php

use App\Livewire\IrrigationDashboard;
use App\Models\Schedule;
use App\Models\SystemSetting;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Models\Valve;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['irrigation.device_token' => null, 'irrigation.max_safe_pressure_bar' => 4.0]);
    $this->travelTo(CarbonImmutable::parse('2026-06-01 07:15:00', config('app.timezone')));
    $this->actingAs(User::factory()->create());

    foreach (range(1, 4) as $valveNumber) {
        Valve::factory()->create(['valve_number' => $valveNumber, 'name' => "Bölme {$valveNumber}"]);
    }

    Schedule::factory()->create([
        'valve_id' => Valve::query()->where('valve_number', 2)->value('id'),
        'days_of_week' => ['monday'],
        'start_time' => '07:00',
        'duration_minutes' => 60,
    ]);
});

function syncPressure(float $pressureBar): TestResponse
{
    return test()->postJson('/api/v1/irrigation/sync', [
        'pressure_bar' => $pressureBar,
        'inverter_hz' => 45,
        'inverter_status' => 'RUN',
        'inverter_current' => 6,
    ])->assertOk();
}

function expectPressureStop(TestResponse $response): void
{
    expect($response->json())->toBe([
        'status' => 'success',
        'command' => 'FORCE_STOP',
        'mode' => 'safe-stop',
        'target_hz' => 0,
        'set_valves' => [false, false, false, false],
        'safety' => [
            'max_pressure_bar' => 4,
            'emergency_stop' => false,
            'pressure_shutdown' => true,
            'shutdown_reason' => 'pressure_limit',
        ],
        'active_schedule' => null,
    ]);
}

it('program sürse de basınç düşünce kapalı kalır', function () {
    expectPressureStop(syncPressure(4.01));

    foreach ([4.0, 2.5, 0.0, 2.5] as $pressureBar) {
        expectPressureStop(syncPressure($pressureBar));
    }

    expect(TelemetryLog::query()->count())->toBe(5);
});

it('eşik değerinde kapanmaz', function () {
    syncPressure(4.0)
        ->assertJsonPath('command', 'RUN_SEQUENCE')
        ->assertJsonPath('set_valves', [false, true, false, false]);

    expect(SystemSetting::boolValue('pressure_safety_tripped'))->toBeFalse();
});

it('manuel modda birden çok bölme açıkken de kapalı kalır', function () {
    SystemSetting::put('system_mode', 'manual');
    Valve::query()->whereIn('valve_number', [1, 3, 4])->update(['is_active' => true]);

    expectPressureStop(syncPressure(6));

    Valve::query()->whereIn('valve_number', [1, 3])->update(['is_active' => true]);

    expectPressureStop(syncPressure(2));
    expect(Valve::query()->where('is_active', true)->count())->toBe(0);
});

it('sonraki programda da kendiliğinden başlamaz', function () {
    expectPressureStop(syncPressure(5));

    $this->travelTo(CarbonImmutable::parse('2026-06-08 07:15:00', config('app.timezone')));

    expectPressureStop(syncPressure(2));
});

it('kapanma anının basıncını ve zamanını düşük ölçümlerle ezmez', function () {
    syncPressure(5.2);
    $trippedAt = SystemSetting::value('pressure_safety_tripped_at');

    $this->travel(5)->minutes();
    syncPressure(1.1);

    expect(SystemSetting::floatValue('pressure_safety_pressure_bar', 0))->toBe(5.2)
        ->and(SystemSetting::value('pressure_safety_tripped_at'))->toBe($trippedAt);
});

it('mod değişikliği ve sınırın yükseltilmesi kilidi açmaz', function () {
    syncPressure(5);

    Livewire::test(IrrigationDashboard::class)
        ->call('toggleSystemMode')
        ->call('toggleSystemMode')
        ->set('max_safe_pressure_bar', 10)
        ->call('saveAutomationSettings')
        ->assertHasNoErrors();

    syncPressure(2)
        ->assertJsonPath('command', 'FORCE_STOP')
        ->assertJsonPath('safety.shutdown_reason', 'pressure_limit');
});

it('panelden yeniden başlatılınca çalışır, basınç hâlâ yüksekse yeniden kapanır', function () {
    syncPressure(5);

    Livewire::test(IrrigationDashboard::class)->call('resumeAutomation');

    syncPressure(2)
        ->assertJsonPath('command', 'RUN_SEQUENCE')
        ->assertJsonPath('set_valves', [false, true, false, false]);

    expectPressureStop(syncPressure(5));
    expectPressureStop(syncPressure(2));
});

it('kilitliyken tahliyeye motorsuz izin verir, tahliye bitince kapalı kalır', function () {
    $drainValve = Valve::query()->where('valve_number', 4)->sole();
    SystemSetting::put('drain_valve_id', $drainValve->id);
    syncPressure(5);

    $dashboard = Livewire::test(IrrigationDashboard::class)->call('toggleDrainMode')->assertSee('Tahliye modu');

    syncPressure(5)
        ->assertJsonPath('command', 'RUN_SEQUENCE')
        ->assertJsonPath('mode', 'drain')
        ->assertJsonPath('target_hz', 0)
        ->assertJsonPath('set_valves', [false, false, false, true]);

    $dashboard->call('toggleDrainMode');

    expectPressureStop(syncPressure(1));
});

it('acil durdurma kilitten önce bildirilir', function () {
    syncPressure(5);
    SystemSetting::put('emergency_stop', true);

    syncPressure(2)
        ->assertJsonPath('command', 'FORCE_STOP')
        ->assertJsonPath('safety.emergency_stop', true)
        ->assertJsonPath('safety.shutdown_reason', 'emergency_stop');
});

it('panel kilitliyken hiçbir bölmeyi suluyor göstermez ve vana açtırmaz', function () {
    syncPressure(5);
    syncPressure(2);

    Livewire::test(IrrigationDashboard::class)
        ->assertSee('Basınçtan dolayı sistem kapandı')
        ->assertSee('siz yeniden başlatana kadar kapalı kalır')
        ->assertSeeInOrder(['Açık bölme', '0/4'])
        ->assertDontSee('Suluyor')
        ->assertDontSee('dk kaldı');

    SystemSetting::put('system_mode', 'manual');

    Livewire::test(IrrigationDashboard::class)
        ->call('toggleValve', Valve::query()->value('id'))
        ->assertSet('notice_tone', 'danger');

    expect(Valve::query()->where('is_active', true)->count())->toBe(0);
});

it('panel acil durdurmada çalışan programı suluyor göstermez', function () {
    syncPressure(2);
    SystemSetting::put('emergency_stop', true);

    Livewire::test(IrrigationDashboard::class)->assertDontSee('Suluyor')->assertDontSee('dk kaldı');
});
