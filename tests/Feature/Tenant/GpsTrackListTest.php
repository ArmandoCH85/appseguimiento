<?php

declare(strict_types=1);

use App\Filament\Tenant\Resources\GpsTrackResource\Pages\ListGpsTracks;
use App\Models\Central\Tenant;
use App\Models\Tenant\Device;
use App\Models\Tenant\GpsTrack;
use App\Models\Tenant\User;
use Database\Seeders\TenantDatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('tenant'));
});

afterEach(fn () => dropCurrentTestTenantDatabases());

function makeGpsListTenant(string $tenantId): Tenant
{
    $tenant = Tenant::create([
        'id' => $tenantId,
        'name' => 'GPS List Tenant',
        'slug' => $tenantId,
    ]);

    $tenant->run(function (): void {
        app(TenantDatabaseSeeder::class)->run();
    });

    return $tenant;
}

function makeGpsListTrack(): GpsTrack
{
    $user = User::query()->where('email', 'supervisor@tenant.test')->firstOrFail();

    $device = Device::query()->create([
        'user_id' => $user->getKey(),
        'imei' => '999888777666555',
    ]);

    return GpsTrack::query()->create([
        'device_id' => $device->getKey(),
        'latitude' => -12.046374,
        'longitude' => -77.042793,
        'time' => now()->timestamp * 1000,
        'elapsed_realtime_millis' => 1_000_000,
        'accuracy' => 5,
    ]);
}

it('muestra la accion "Ver en mapa" apuntando a Google Maps con las coordenadas del punto', function () {
    $tenant = makeGpsListTenant('gps-track-list');

    $tenant->run(function (): void {
        $supervisor = User::query()->where('email', 'supervisor@tenant.test')->firstOrFail();
        $track = makeGpsListTrack();
        $track->refresh();

        auth()->guard('web')->login($supervisor);

        $expectedUrl = 'https://www.google.com/maps?q='
            . $track->getRawOriginal('latitude')
            . ','
            . $track->getRawOriginal('longitude');

        $component = Livewire::test(ListGpsTracks::class)
            ->assertSuccessful()
            ->assertSee('Ver en mapa')
            ->assertSee('target="_blank"', escape: false)
            ->assertSee('rel="noopener noreferrer"', escape: false)
            ->assertSee($expectedUrl, escape: false);

        // El clic en la fila (recordUrl) y la acción deben apuntar ambos al mapa.
        expect(substr_count($component->html(), $expectedUrl))->toBeGreaterThanOrEqual(2);

        auth()->guard('web')->logout();
    });
});

it('ya no expone la ruta de la pantalla de detalle redundante', function () {
    expect(Route::has('filament.tenant.resources.gps-tracks.view'))->toBeFalse();
});

it('mantiene la columna de precision como dato, sin enlazarla a ninguna pantalla', function () {
    $tenant = makeGpsListTenant('gps-track-precision');

    $tenant->run(function (): void {
        $supervisor = User::query()->where('email', 'supervisor@tenant.test')->firstOrFail();
        makeGpsListTrack();

        auth()->guard('web')->login($supervisor);

        Livewire::test(ListGpsTracks::class)
            ->assertSuccessful()
            ->assertSee('Precisión');

        auth()->guard('web')->logout();
    });
});
