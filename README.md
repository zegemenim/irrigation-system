# Güneş Enerjili Akıllı Sulama Sistemi

Tarladaki sulama vanalarını, pompa sürücüsünü (inverter) ve projektör rölelerini uzaktan izleyip yöneten Laravel uygulaması. ESP32 tabanlı saha cihazları ölçümlerini düzenli olarak sunucuya gönderir, uygulayacakları komutu aynı isteğin yanıtında alır.

> **Dikkat:** Bu uygulama gerçek donanımı yönetir. Cihaz API'sindeki adresler, alan adları, türler ve durum kodları sahadaki cihaz yazılımıyla sözleşmedir; cihaz yazılımı güncellenmeden değiştirilmemelidir.

## Ne yapar?

- **Sulama:** Dört bölmeyi elle veya haftalık/döngüsel programlarla açar, pompanın hedef frekansını belirler.
- **Emniyet:** Acil durdurma veya basınç sınırının aşılması halinde cihaza `FORCE_STOP` döner. Basınç düşse de sistem panelden yeniden başlatılana kadar kapalı kalır. Tahliye modunda motor çalıştırılmadan seçili vana açılır.
- **Işık kontrolü:** Projektör rölelerini elle veya hareket sensörleriyle açar.
- **Rüzgâr ölçümü:** Rüzgâr hızını kaydeder, tahmini türbin üretimini ve istatistikleri gösterir.
- **Yönetim:** Vana, program, röle, sensör ve kullanıcı kayıtları yönetim panelinden düzenlenir.

## Mimari

```text
ESP32 (sulama) ──POST /api/v1/irrigation/sync──┐
ESP32 (röle)   ──POST /api/v1/relay/sync───────┼──► Laravel ──► SQLite
Rüzgâr sensörü ──POST /api/wind-data───────────┘       │
                                                       ├── /        sulama paneli (Livewire)
                                                       ├── /relay   ışık paneli (Livewire)
                                                       ├── /wind    rüzgâr analizi
                                                       └── /admin   yönetim paneli (Filament)
```

Sunucu cihaza kendiliğinden bağlanmaz. Paneldeki bir komut, cihazın bir sonraki eşitleme isteğinde iletilir.

| Yer | Görev |
| --- | --- |
| `app/Actions` | Cihaza dönecek komutun ve etkin programın hesaplanması |
| `app/Http/Controllers/Api`, `app/Http/Requests` | Cihaz uçları, anahtar kontrolü ve veri doğrulama |
| `app/Livewire`, `resources/views` | Kullanıcı panelleri |
| `app/Filament` | Yönetim paneli |
| `config/irrigation.php`, `config/relay.php` | Vana sayısı, frekans ve basınç varsayılanları, röle sayıları |

Teknolojiler: PHP 8.4, Laravel 11, Livewire 3, Filament 3, Tailwind CSS 4, Vite, Pest.

## Geliştirme ortamı

Gerekenler: PHP 8.4+ (`intl`, `zip`, `pdo_sqlite`), Composer, Node.js 22 ve npm.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm ci
npm run build
php artisan serve
```

İlk yönetici hesabı için `.env` dosyasında `ADMIN_EMAIL` ve `ADMIN_PASSWORD` değerlerini doldurup `php artisan db:seed` çalıştırın. Biri boşsa hesap oluşturulmaz; aynı e-postayla kayıtlı hesap değiştirilmez. Seeder vana durumlarını, sistem modunu, acil durdurmayı ve sınır değerlerini de başlangıç haline döndürür; bu yüzden çalışan bir sistemde kullanmayın.

`npm run build` yazı tipini internetten indirir, bu nedenle ağ bağlantısı ister.

### Ayarlar

| Değişken | Anlamı | Varsayılan |
| --- | --- | --- |
| `IRRIGATION_DEVICE_TOKEN` | Sulama ve röle cihazlarının ortak anahtarı | boş |
| `IRRIGATION_VALVE_COUNT` | Vana sayısı | `4` |
| `IRRIGATION_MAX_SAFE_PRESSURE_BAR` | Basınç sınırı (bar) | `4.0` |
| `IRRIGATION_DEFAULT_TARGET_HZ` | Otomatik mod frekansı (Hz) | `50.0` |
| `IRRIGATION_MANUAL_TARGET_HZ` | Manuel mod frekansı (Hz) | `45.0` |
| `IRRIGATION_MAX_TARGET_HZ` | Frekans üst sınırı (Hz) | `55.0` |
| `ADMIN_EMAIL` / `ADMIN_PASSWORD` | Seeder'ın açacağı ilk yönetici hesabı | boş |
| `RELAY_COUNT` / `RELAY_SENSOR_COUNT` | Röle ve hareket sensörü sayısı | `8` / `2` |

Basınç sınırı ve mod frekansları ilk açılışta veritabanına yazılır; sonrasında panelden kaydedilen değer geçerlidir.

Anahtar ve şifreleri depoya eklemeyin, yalnızca `.env` dosyasında tutun.

## Cihaz API'si

Sulama ve röle uçları anahtarı `X-Device-Token` başlığında bekler. Eksik veya yanlış anahtar `403` alır. Anahtar tanımlanmamışsa istekler yalnızca canlı olmayan ortamda kabul edilir.

Ortak yanıtlar: hatalı veri `422`, yanlış HTTP metodu `405`, istek sınırının aşılması `429` (IP başına dakikada 60 istek; sulama ucunun sınırı diğer uçlardan ayrıdır).

### `POST /api/v1/irrigation/sync`

| Alan | Tür | Zorunlu | Aralık |
| --- | --- | --- | --- |
| `pressure_bar` | sayı | evet | en az 0 bar; 16 bar üstü her zaman basınç kapanmasıdır |
| `temperature_celsius` | sayı / null | hayır | −40–85 °C |
| `humidity_percent` | sayı / null | hayır | 0–100 % |
| `inverter_hz` | sayı | evet | 0–80 Hz |
| `inverter_status` | metin | evet | `RUN`, `STOP`, `FAULT` |
| `inverter_current` | sayı | evet | 0–200 A |
| `error_code` | tam sayı | hayır | 0–65535 |

Yanıt (`200`):

```json
{
  "status": "success",
  "command": "RUN_SEQUENCE",
  "mode": "auto",
  "target_hz": 50,
  "set_valves": [false, true, false, false],
  "safety": {
    "max_pressure_bar": 4,
    "emergency_stop": false,
    "pressure_shutdown": false,
    "shutdown_reason": null
  },
  "active_schedule": { "id": 1, "valve_id": 2, "valve_number": 2, "duration_minutes": 30 }
}
```

- `command`: `RUN_SEQUENCE` veya `FORCE_STOP`
- `mode`: `auto`, `manual`, `drain` veya `safe-stop`
- `set_valves`: vana numarası sırasıyla açık/kapalı durumları
- `shutdown_reason`: `emergency_stop`, `pressure_limit` veya `null`
- `active_schedule`: çalışan program yoksa `null`

Basınç kapanmasında cihaz, ölçüm normale dönse bile panelden yeniden başlatılana kadar `FORCE_STOP` ve `pressure_limit` alır. Tahliye modu istisnadır: `target_hz` 0 kalır, yalnızca tahliye vanası açılır.

### `POST /api/v1/relay/sync`

```json
{ "sensors": [{ "sensor_number": 1, "motion_detected": true }] }
```

`sensor_number` 1–10 arasında tam sayı, `motion_detected` boolean'dır. Yanıt (`200`), röle numarası sırasıyla durumları verir:

```json
{ "status": "success", "set_relays": [true, false, false, false, false, false, false, false] }
```

Hareket algılanınca sensöre bağlı röleler açılır. Hareketin bitmesi röleleri kapatmaz.

### `POST /api/wind-data`

Anahtar istemez. `wind_speed` (0–80 m/s) zorunludur. Yanıt (`201`):

```json
{
  "status": "success",
  "message": "Veri başarıyla kaydedildi",
  "data": {
    "id": 1,
    "wind_speed": 12.5,
    "generated_power": 500,
    "timestamp": "14:30:00",
    "recorded_at": "2026-01-01T11:30:00.000000Z"
  }
}
```

### `GET /api/chart-data`

Rüzgâr sayfasının veri kaynağıdır. İsteğe bağlı `minutes` ya da `from` ve `to` parametrelerini alır; `data` dizisinde yukarıdaki `data` nesnesiyle aynı alanları eskiden yeniye döner.

## Panellerde veri güncelliği

Son ölçüm iki dakikadan eskiyse paneller bunu "Veri eski" uyarısıyla belirtir. Bu durumda sulama panelindeki vana bilgisi, sahadaki doğrulanmış durumu değil sunucudaki komutu gösterir.

## Testler

```bash
php artisan test
```

Testler bellekteki SQLite veritabanını kullanır; gerçek cihaza veya canlı sunucuya bağlanmaz. Panel testleri için önce `npm run build` çalıştırılmalıdır.

Cihaz sözleşmesi `tests/Feature/DeviceApiContractTest.php` dosyasında sabitlenmiştir. Yalnızca onu çalıştırmak için:

```bash
php artisan test --filter=DeviceApiContract
```
