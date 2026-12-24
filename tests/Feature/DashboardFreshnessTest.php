<?php

use App\Livewire\IrrigationDashboard;
use App\Models\Schedule;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Models\Valve;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 07:15:00', config('app.timezone')));
    $this->actingAs(User::factory()->create());

    foreach (range(1, 4) as $valveNumber) {
        Valve::factory()->create(['valve_number' => $valveNumber]);
    }

    Schedule::factory()->create([
        'valve_id' => Valve::query()->where('valve_number', 2)->value('id'),
        'days_of_week' => ['monday'],
        'start_time' => '07:00',
        'duration_minutes' => 30,
    ]);
});

it('telemetri yokken boş durumu gösterir', function () {
    Livewire::test(IrrigationDashboard::class)
        ->assertSee('Cihazdan henüz veri gelmedi')
        ->assertDontSee('Veri eski')
        ->assertDontSee('Suluyor');
});

it('güncel telemetride uyarı göstermez', function () {
    TelemetryLog::factory()->create(['created_at' => now()->subSeconds(30)]);

    Livewire::test(IrrigationDashboard::class)
        ->assertDontSee('Veri eski')
        ->assertDontSee('Cihazdan henüz veri gelmedi')
        ->assertSee('Suluyor')
        ->assertSeeInOrder(['Açık bölme', '1/4']);
});

it('eski telemetriyi belirtir ve vananın yalnızca komutunu gösterir', function () {
    TelemetryLog::factory()->create(['created_at' => now()->subMinutes(47)]);

    Livewire::test(IrrigationDashboard::class)
        ->assertSee('Veri eski: cihazdan son veri 47 dakika önce geldi')
        ->assertSee('Açık komutu')
        ->assertDontSee('Suluyor');
});
