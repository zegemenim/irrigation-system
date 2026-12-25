<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('e-posta veya şifre tanımlı değilse yönetici hesabı oluşturmaz', function (?string $email, ?string $password) {
    config(['irrigation.admin.email' => $email, 'irrigation.admin.password' => $password]);

    $this->seed(DatabaseSeeder::class);

    expect(User::query()->count())->toBe(0);
    $this->assertDatabaseCount('valves', 4);
})->with([
    'ikisi de yok' => [null, null],
    'şifre yok' => ['admin@example.test', null],
    'şifre boş' => ['admin@example.test', ''],
    'e-posta yok' => [null, 'random-value'],
]);

it('ortamdan gelen bilgilerle yönetici oluşturur', function () {
    $password = Str::random(24);
    config(['irrigation.admin.email' => 'admin@example.test', 'irrigation.admin.password' => $password]);

    $this->seed(DatabaseSeeder::class);

    $admin = User::query()->sole();

    expect($admin->email)->toBe('admin@example.test')
        ->and($admin->is_admin)->toBeTrue()
        ->and(Hash::check($password, $admin->password))->toBeTrue();
});

it('var olan hesabın şifresine, adına ve yetkisine dokunmaz', function () {
    $user = User::factory()->create(['email' => 'admin@example.test', 'is_admin' => false]);
    config(['irrigation.admin.email' => 'admin@example.test', 'irrigation.admin.password' => Str::random(24)]);

    $this->seed(DatabaseSeeder::class);

    expect(User::query()->sole()->getAttributes())->toEqual($user->fresh()->getAttributes());
});
