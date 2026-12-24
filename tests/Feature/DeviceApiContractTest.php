<?php

/*
|--------------------------------------------------------------------------
| Cihaz API sözleşmesi
|--------------------------------------------------------------------------
|
| Sahadaki ESP32 ve röle cihazları bu adres, alan adı, tür ve durum kodlarına
| göre programlandı. Buradaki bir test kırılıyorsa cihaz yazılımı da
| güncellenmeden değişiklik canlıya alınmamalıdır.
|
*/

use App\Models\MotionLog;
use App\Models\Relay;
use App\Models\Schedule;
use App\Models\Sensor;
use App\Models\SystemSetting;
use App\Models\TelemetryLog;
use App\Models\Valve;
use App\Models\WindLog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const CONTRACT_DEVICE_TOKEN = 'contract-test-token';

beforeEach(function () {
    config([
        'irrigation.device_token' => CONTRACT_DEVICE_TOKEN,
        'irrigation.valve_count' => 4,
        'irrigation.max_safe_pressure_bar' => 4.0,
        'irrigation.default_target_hz' => 50.0,
        'irrigation.manual_target_hz' => 45.0,
        'irrigation.max_target_hz' => 55.0,
    ]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @return array<string, string>
 */
function deviceHeaders(string $token = CONTRACT_DEVICE_TOKEN): array
{
    return ['X-Device-Token' => $token];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function irrigationPayload(array $overrides = []): array
{
    return array_merge([
        'pressure_bar' => 3.4,
        'temperature_celsius' => 27.6,
        'humidity_percent' => 62.4,
        'inverter_hz' => 48.5,
        'inverter_status' => 'RUN',
        'inverter_current' => 6.2,
        'error_code' => 7,
    ], $overrides);
}

/**
 * @param  array<int, int>  $openValveNumbers
 */
function createValves(array $openValveNumbers = []): void
{
    foreach (range(1, 4) as $valveNumber) {
        Valve::factory()->create([
            'valve_number' => $valveNumber,
            'is_active' => in_array($valveNumber, $openValveNumbers, true),
        ]);
    }
}

describe('adresler ve metotlar', function () {
    it('cihaz adreslerini ve HTTP metotlarını korur', function (string $routeName, string $method, string $path) {
        $route = app('router')->getRoutes()->getByName($routeName);

        expect($route)->not->toBeNull()
            ->and($route->uri())->toBe($path)
            ->and($route->methods())->toContain($method);
    })->with([
        ['api.v1.irrigation.sync', 'POST', 'api/v1/irrigation/sync'],
        ['api.v1.relay.sync', 'POST', 'api/v1/relay/sync'],
        ['api.wind-data.store', 'POST', 'api/wind-data'],
        ['api.wind.chart-data', 'GET', 'api/chart-data'],
    ]);

    it('yanlış metotla gelen isteğe 405 döner', function (string $method, string $path) {
        $this->json($method, $path)->assertMethodNotAllowed();
    })->with([
        ['GET', '/api/v1/irrigation/sync'],
        ['GET', '/api/v1/relay/sync'],
        ['GET', '/api/wind-data'],
        ['POST', '/api/chart-data'],
    ]);
});

describe('cihaz anahtarı', function () {
    it('eksik veya yanlış anahtarı 403 ile reddeder ve kayıt oluşturmaz', function (string $path, array $headers) {
        createValves([1]);

        $this->postJson($path, irrigationPayload(['sensors' => [['sensor_number' => 1, 'motion_detected' => true]]]), $headers)
            ->assertForbidden()
            ->assertJsonStructure(['message']);

        expect(TelemetryLog::query()->count())->toBe(0)
            ->and(MotionLog::query()->count())->toBe(0)
            ->and(Valve::query()->where('is_active', true)->count())->toBe(1);
    })->with([
        'sulama / başlık yok' => ['/api/v1/irrigation/sync', []],
        'sulama / yanlış anahtar' => ['/api/v1/irrigation/sync', ['X-Device-Token' => 'wrong']],
        'sulama / bearer kabul edilmez' => ['/api/v1/irrigation/sync', ['Authorization' => 'Bearer '.CONTRACT_DEVICE_TOKEN]],
        'röle / başlık yok' => ['/api/v1/relay/sync', []],
        'röle / yanlış anahtar' => ['/api/v1/relay/sync', ['X-Device-Token' => 'wrong']],
        'röle / bearer kabul edilmez' => ['/api/v1/relay/sync', ['Authorization' => 'Bearer '.CONTRACT_DEVICE_TOKEN]],
    ]);

    it('anahtarı veri doğrulamasından önce kontrol eder', function (string $path) {
        $this->postJson($path, [])->assertForbidden();
        $this->postJson($path, [], deviceHeaders())->assertUnprocessable();
    })->with(['/api/v1/irrigation/sync', '/api/v1/relay/sync']);

    it('canlı ortamda anahtar tanımlı değilse istekleri reddeder', function (string $path) {
        config(['irrigation.device_token' => null]);
        app()->detectEnvironment(fn (): string => 'production');

        $this->postJson($path, irrigationPayload(['sensors' => [['sensor_number' => 1, 'motion_detected' => true]]]))
            ->assertForbidden();
    })->with(['/api/v1/irrigation/sync', '/api/v1/relay/sync']);

    it('rüzgâr uçları anahtar istemez', function () {
        $this->postJson('/api/wind-data', ['wind_speed' => 1])->assertCreated();
        $this->getJson('/api/chart-data')->assertOk();
    });
});

describe('POST /api/v1/irrigation/sync', function () {
    it('gönderilen alanları birimlerini değiştirmeden saklar', function () {
        createValves();

        $this->postJson('/api/v1/irrigation/sync', irrigationPayload(), deviceHeaders())->assertOk();

        expect(TelemetryLog::query()->sole()->only(array_keys(irrigationPayload())))->toBe(irrigationPayload());
    });

    it('isteğe bağlı alanlar olmadan da çalışır', function () {
        createValves();
        $payload = irrigationPayload();
        unset($payload['temperature_celsius'], $payload['humidity_percent'], $payload['error_code']);

        $this->postJson('/api/v1/irrigation/sync', $payload, deviceHeaders())->assertOk();

        $log = TelemetryLog::query()->sole();

        expect($log->temperature_celsius)->toBeNull()
            ->and($log->humidity_percent)->toBeNull()
            ->and($log->error_code)->toBe(0);
    });

    it('manuel modda gövdeyi birebir korur', function () {
        createValves([1, 3]);
        SystemSetting::put('system_mode', 'manual');

        $response = $this->postJson('/api/v1/irrigation/sync', irrigationPayload(), deviceHeaders())->assertOk();

        expect($response->getContent())->toBe(
            '{"status":"success","command":"RUN_SEQUENCE","mode":"manual","target_hz":45,"set_valves":[true,false,true,false],'
            .'"safety":{"max_pressure_bar":4,"emergency_stop":false,"pressure_shutdown":false,"shutdown_reason":null},"active_schedule":null}'
        );
        $response->assertHeader('Content-Type', 'application/json');
    });

    it('otomatik modda çalışan programı bildirir', function () {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-01 07:15:00', config('app.timezone')));
        createValves();
        $valve = Valve::query()->where('valve_number', 2)->sole();
        $schedule = Schedule::factory()->create([
            'valve_id' => $valve->id,
            'days_of_week' => ['monday'],
            'start_time' => '07:00',
            'duration_minutes' => 30,
            'target_hz' => 42.5,
        ]);

        $response = $this->postJson('/api/v1/irrigation/sync', irrigationPayload(), deviceHeaders())->assertOk();

        expect($response->json())->toBe([
            'status' => 'success',
            'command' => 'RUN_SEQUENCE',
            'mode' => 'auto',
            'target_hz' => 42.5,
            'set_valves' => [false, true, false, false],
            'safety' => [
                'max_pressure_bar' => 4,
                'emergency_stop' => false,
                'pressure_shutdown' => false,
                'shutdown_reason' => null,
            ],
            'active_schedule' => [
                'id' => $schedule->id,
                'valve_id' => $valve->id,
                'valve_number' => 2,
                'duration_minutes' => 30,
            ],
        ]);
    });

    it('otomatik modda program yokken vanaları kapalı ve hedefi sıfır döner', function () {
        createValves();

        $this->postJson('/api/v1/irrigation/sync', irrigationPayload(), deviceHeaders())
            ->assertOk()
            ->assertJsonPath('command', 'RUN_SEQUENCE')
            ->assertJsonPath('mode', 'auto')
            ->assertJsonPath('target_hz', 0)
            ->assertJsonPath('set_valves', [false, false, false, false])
            ->assertJsonPath('active_schedule', null);
    });

    it('acil durdurmada gövdeyi birebir korur', function () {
        createValves([1, 3]);
        SystemSetting::put('emergency_stop', true);

        $response = $this->postJson('/api/v1/irrigation/sync', irrigationPayload(), deviceHeaders())->assertOk();

        expect($response->getContent())->toBe(
            '{"status":"success","command":"FORCE_STOP","mode":"safe-stop","target_hz":0,"set_valves":[false,false,false,false],'
            .'"safety":{"max_pressure_bar":4,"emergency_stop":true,"pressure_shutdown":false,"shutdown_reason":"emergency_stop"},"active_schedule":null}'
        );
    });

    it('basınç yalnızca eşiği aşınca durdurur', function () {
        createValves([1]);
        SystemSetting::put('system_mode', 'manual');

        $this->postJson('/api/v1/irrigation/sync', irrigationPayload(['pressure_bar' => 4.0]), deviceHeaders())
            ->assertOk()
            ->assertJsonPath('command', 'RUN_SEQUENCE');

        $response = $this->postJson('/api/v1/irrigation/sync', irrigationPayload(['pressure_bar' => 4.01]), deviceHeaders())->assertOk();

        expect($response->getContent())->toBe(
            '{"status":"success","command":"FORCE_STOP","mode":"safe-stop","target_hz":0,"set_valves":[false,false,false,false],'
            .'"safety":{"max_pressure_bar":4,"emergency_stop":false,"pressure_shutdown":true,"shutdown_reason":"pressure_limit"},"active_schedule":null}'
        );
    });

    it('tahliye modunda vana açıkken hedefi sıfır tutar', function () {
        createValves([4]);
        SystemSetting::put('system_mode', 'manual');
        SystemSetting::put('drain_mode', true);

        $this->postJson('/api/v1/irrigation/sync', irrigationPayload(['pressure_bar' => 5.0]), deviceHeaders())
            ->assertOk()
            ->assertJsonPath('command', 'RUN_SEQUENCE')
            ->assertJsonPath('mode', 'drain')
            ->assertJsonPath('target_hz', 0)
            ->assertJsonPath('set_valves', [false, false, false, true]);
    });

    it('zorunlu alan eksikse 422 döner', function (string $field) {
        $payload = irrigationPayload();
        unset($payload[$field]);

        $this->postJson('/api/v1/irrigation/sync', $payload, deviceHeaders())
            ->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors' => [$field]]);

        expect(TelemetryLog::query()->count())->toBe(0);
    })->with(['pressure_bar', 'inverter_hz', 'inverter_status', 'inverter_current']);

    it('sınır değerleri kabul eder', function (array $overrides) {
        createValves();

        $this->postJson('/api/v1/irrigation/sync', irrigationPayload($overrides), deviceHeaders())->assertOk();
    })->with([
        'alt sınırlar' => [['pressure_bar' => 0, 'temperature_celsius' => -40, 'humidity_percent' => 0, 'inverter_hz' => 0, 'inverter_current' => 0, 'error_code' => 0]],
        'üst sınırlar' => [['pressure_bar' => 16, 'temperature_celsius' => 85, 'humidity_percent' => 100, 'inverter_hz' => 80, 'inverter_current' => 200, 'error_code' => 65535]],
        'boş ortam değerleri' => [['temperature_celsius' => null, 'humidity_percent' => null]],
        'STOP' => [['inverter_status' => 'STOP']],
        'FAULT' => [['inverter_status' => 'FAULT']],
    ]);

    it('sınır dışı değerlere 422 döner', function (string $field, mixed $value) {
        $this->postJson('/api/v1/irrigation/sync', irrigationPayload([$field => $value]), deviceHeaders())
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    })->with([
        ['pressure_bar', -0.1],
        ['pressure_bar', 16.1],
        ['temperature_celsius', 85.1],
        ['humidity_percent', 100.1],
        ['inverter_hz', 80.1],
        ['inverter_current', 200.1],
        ['inverter_status', 'run'],
        ['error_code', 65536],
    ]);
});

describe('POST /api/v1/relay/sync', function () {
    beforeEach(function () {
        foreach (range(1, 8) as $relayNumber) {
            Relay::factory()->create(['relay_number' => $relayNumber]);
        }

        $this->sensor = Sensor::factory()->create(['sensor_number' => 1]);
        $this->sensor->relays()->attach(Relay::query()->whereIn('relay_number', [2, 5])->pluck('id'));
    });

    it('röle durumlarını numara sırasıyla ve boolean olarak döner', function () {
        $response = $this->postJson('/api/v1/relay/sync', [
            'sensors' => [['sensor_number' => 1, 'motion_detected' => true]],
        ], deviceHeaders())->assertOk();

        expect($response->getContent())->toBe(
            '{"status":"success","set_relays":[false,true,false,false,true,false,false,false]}'
        );
    });

    it('hareket bitince açık röleleri kendiliğinden kapatmaz', function () {
        Relay::query()->where('relay_number', 2)->update(['is_active' => true]);

        $this->postJson('/api/v1/relay/sync', [
            'sensors' => [['sensor_number' => 1, 'motion_detected' => false]],
        ], deviceHeaders())
            ->assertOk()
            ->assertExactJson([
                'status' => 'success',
                'set_relays' => [false, true, false, false, false, false, false, false],
            ]);
    });

    it('kayıtlı olmayan sensörü yok sayar ama başarılı döner', function () {
        $this->postJson('/api/v1/relay/sync', [
            'sensors' => [['sensor_number' => 9, 'motion_detected' => true]],
        ], deviceHeaders())
            ->assertOk()
            ->assertJsonPath('status', 'success');

        expect(MotionLog::query()->count())->toBe(0);
    });

    it('motion_detected için 0 ve 1 değerlerini kabul eder', function (int $value) {
        $this->postJson('/api/v1/relay/sync', [
            'sensors' => [['sensor_number' => 1, 'motion_detected' => $value]],
        ], deviceHeaders())->assertOk();

        expect(MotionLog::query()->sole()->motion_detected)->toBe((bool) $value);
    })->with([0, 1]);

    it('hatalı veriye 422 döner', function (array $payload, string $errorKey) {
        $this->postJson('/api/v1/relay/sync', $payload, deviceHeaders())
            ->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors'])
            ->assertJsonValidationErrors($errorKey);
    })->with([
        'sensors yok' => [[], 'sensors'],
        'sensors boş' => [['sensors' => []], 'sensors'],
        'sensor_number yok' => [['sensors' => [['motion_detected' => true]]], 'sensors.0.sensor_number'],
        'sensor_number sınır dışı' => [['sensors' => [['sensor_number' => 11, 'motion_detected' => true]]], 'sensors.0.sensor_number'],
        'motion_detected yok' => [['sensors' => [['sensor_number' => 1]]], 'sensors.0.motion_detected'],
    ]);
});

describe('rüzgâr uçları', function () {
    it('ölçümü 201 ile kaydeder ve alan adlarını korur', function () {
        $response = $this->postJson('/api/wind-data', ['wind_speed' => 12.5])->assertCreated();

        expect(array_keys($response->json()))->toBe(['status', 'message', 'data'])
            ->and($response->json('status'))->toBe('success')
            ->and($response->json('message'))->toBe('Veri başarıyla kaydedildi')
            ->and(array_keys($response->json('data')))->toBe(['id', 'wind_speed', 'generated_power', 'timestamp', 'recorded_at'])
            ->and($response->json('data.wind_speed'))->toBe(12.5)
            ->and($response->json('data.generated_power'))->toBe(500)
            ->and($response->json('data.timestamp'))->toMatch('/^\d{2}:\d{2}:\d{2}$/')
            ->and($response->json('data.recorded_at'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/');

        expect(WindLog::query()->sole()->wind_speed)->toBe(12.5);
    });

    it('geçersiz hıza 422 döner', function (array $payload) {
        $this->postJson('/api/wind-data', $payload)
            ->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors' => ['wind_speed']]);
    })->with([
        'eksik' => [[]],
        'negatif' => [['wind_speed' => -0.1]],
        'çok yüksek' => [['wind_speed' => 80.1]],
        'sayı değil' => [['wind_speed' => 'abc']],
    ]);

    it('grafik verisini eskiden yeniye aynı alanlarla döner', function () {
        WindLog::factory()->create(['wind_speed' => 3, 'created_at' => now()->subHours(2)]);
        WindLog::factory()->create(['wind_speed' => 5, 'created_at' => now()->subMinutes(5)]);

        $response = $this->getJson('/api/chart-data')->assertOk()->assertJsonCount(2, 'data');

        expect(array_keys($response->json()))->toBe(['data'])
            ->and(array_keys($response->json('data.0')))->toBe(['id', 'wind_speed', 'generated_power', 'timestamp', 'recorded_at'])
            ->and($response->json('data.*.wind_speed'))->toBe([3, 5]);

        $this->getJson('/api/chart-data?minutes=30')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.wind_speed', 5);
    });

    it('kayıt yokken boş liste döner', function () {
        expect($this->getJson('/api/chart-data')->assertOk()->getContent())->toBe('{"data":[]}');
    });
});

describe('istek sınırı', function () {
    it('dakikada 60 istekten sonra 429 döner', function (string $path, array $payload) {
        createValves();

        foreach (range(1, 60) as $attempt) {
            $this->postJson($path, $payload, deviceHeaders())->assertSuccessful();
        }

        $this->postJson($path, $payload, deviceHeaders())
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');
    })->with([
        'sulama' => ['/api/v1/irrigation/sync', irrigationPayload()],
        'röle' => ['/api/v1/relay/sync', ['sensors' => [['sensor_number' => 1, 'motion_detected' => false]]]],
        'rüzgâr' => ['/api/wind-data', ['wind_speed' => 1]],
    ]);
});
