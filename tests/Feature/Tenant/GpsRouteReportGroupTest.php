<?php

declare(strict_types=1);

use App\Exports\GroupGpsTrackExport;
use App\Filament\Tenant\Pages\GpsRouteReportPage;
use App\Models\Central\Tenant;
use App\Models\Tenant\Device;
use App\Models\Tenant\GpsTrack;
use App\Models\Tenant\User;
use App\Services\GpsRouteReportService;
use Database\Seeders\TenantDatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('tenant'));
});

afterEach(fn () => dropCurrentTestTenantDatabases());

function makeGroupReportTenant(string $tenantId): Tenant
{
    $tenant = Tenant::create([
        'id' => $tenantId,
        'name' => 'Reporte Grupal Tenant',
        'slug' => $tenantId,
    ]);

    $tenant->run(function (): void {
        app(TenantDatabaseSeeder::class)->run();
    });

    return $tenant;
}

/**
 * Crea $count dispositivos con 5 puntos GPS cada uno (todos dentro del día de hoy).
 *
 * @return array{0: User, 1: array<int, Device>}
 */
function makeGroupReportDevices(int $count): array
{
    $admin = User::query()->where('email', 'admin@tenant.test')->firstOrFail();
    $devices = [];

    for ($index = 0; $index < $count; $index++) {
        $device = Device::query()->create([
            'user_id' => $admin->getKey(),
            'imei' => '3569380356438' . str_pad((string) (10 + $index), 2, '0', STR_PAD_LEFT),
        ]);

        for ($point = 0; $point < 5; $point++) {
            GpsTrack::query()->create([
                'device_id' => $device->getKey(),
                'latitude' => -12.046374 + ($index * 0.01) + ($point * 0.0001),
                'longitude' => -77.042793 + ($index * 0.01) + ($point * 0.0001),
                'time' => now()->startOfMinute()->addMinutes($point)->timestamp * 1000,
                'elapsed_realtime_millis' => 1_000_000 + $point,
                'accuracy' => 5 + $point,
            ]);
        }

        $devices[] = $device;
    }

    return [$admin, $devices];
}

it('resuelve el reporte grupal con la misma cantidad de consultas para 1 o varias unidades', function () {
    $tenant = makeGroupReportTenant('gps-group-queries');

    $tenant->run(function (): void {
        [, $devices] = makeGroupReportDevices(3);

        $service = app(GpsRouteReportService::class);
        $ids = array_map(fn (Device $device): string => $device->getKey(), $devices);

        $start = now()->subDay()->timestamp * 1000;
        $end = now()->addDay()->timestamp * 1000;

        DB::enableQueryLog();

        DB::flushQueryLog();
        $oneUnit = $service->buildGroupReport([$ids[0]], $start, $end, 'Hoy');
        $queriesForOne = count(DB::getQueryLog());

        DB::flushQueryLog();
        $threeUnits = $service->buildGroupReport($ids, $start, $end, 'Hoy');
        $queriesForThree = count(DB::getQueryLog());

        DB::disableQueryLog();

        // Sin N+1: el número de consultas no crece con la cantidad de unidades.
        expect($queriesForOne)->toBe(3)
            ->and($queriesForThree)->toBe(3);

        expect($oneUnit->unitsWithData)->toBe(1)
            ->and($threeUnits->unitsWithData)->toBe(3)
            ->and($threeUnits->pointsCount)->toBe(15);

        // Cada unidad recibe un color distinto para la leyenda del mapa.
        $colors = array_map(fn ($unit) => $unit->color, $threeUnits->units);
        expect(array_unique($colors))->toHaveCount(3);

        // Los totales del grupo suman las unidades.
        expect($threeUnits->totals())
            ->toHaveKeys(['units', 'points', 'distance', 'duration', 'duration_sum'])
            ->and($threeUnits->totals()['units'])->toBe(3)
            ->and($threeUnits->totals()['points'])->toBe(15);

        // A nivel grupal se informa la ventana con actividad, no la suma de duraciones.
        expect($threeUnits->totals()['duration'])->toBe($threeUnits->spanHuman);

        // Formato local (coma decimal) y etiquetas compactas para la leyenda.
        expect($service->formatDistance(20790))->toBe('20,79 km')
            ->and($service->formatDistance(820))->toBe('820 m');

        $first = $threeUnits->units[0];
        expect($first->shortLabel())->toContain('…')
            ->and($first->firstTimeShort)->toMatch('/^\d{2}:\d{2}:\d{2}$/')
            ->and($first->toMapRoute())->toHaveKey('short_label');
    });
});

it('genera el reporte grupal al entrar a la página, con la tabla de resumen', function () {
    $tenant = makeGroupReportTenant('gps-group-page');

    $tenant->run(function (): void {
        [$admin, $devices] = makeGroupReportDevices(3);

        auth()->guard('web')->login($admin);

        Livewire::test(GpsRouteReportPage::class)
            ->assertSuccessful()
            ->assertSet('reportGenerated', true)
            ->assertSet('pointsCount', 15)
            ->assertSet('detailDeviceId', null)
            ->assertSee('Recorrido consolidado')
            ->assertSee('Unidades con datos')
            ->assertSee('Puntos GPS')
            ->assertSee('Distancia total')
            ->assertSee('Ventana con actividad')
            ->assertSee('Resumen por unidad')
            ->assertSee('Total del grupo')
            ->assertSee($devices[0]->imei)
            ->assertSee($devices[1]->imei)
            ->assertSee($devices[2]->imei)
            // La información ya no se muestra como badges flotantes sobre el mapa.
            ->assertDontSee('Unidades en el mapa');

        auth()->guard('web')->logout();
    });
});

it('permite abrir el detalle de una unidad y volver a la vista grupal', function () {
    $tenant = makeGroupReportTenant('gps-group-detail');

    $tenant->run(function (): void {
        [$admin, $devices] = makeGroupReportDevices(2);

        auth()->guard('web')->login($admin);

        $component = Livewire::test(GpsRouteReportPage::class)
            ->assertSuccessful()
            ->call('selectUnit', $devices[0]->getKey())
            ->assertSet('detailDeviceId', $devices[0]->getKey())
            ->assertSee('Ver todas las unidades')
            ->call('showGroup')
            ->assertSet('detailDeviceId', null);

        expect($component->instance()->unitReports)->toHaveCount(2);

        auth()->guard('web')->logout();
    });
});

it('selecciona todas las unidades por defecto y respeta el tope del reporte', function () {
    $tenant = makeGroupReportTenant('gps-group-cap');

    $tenant->run(function (): void {
        [$admin, $devices] = makeGroupReportDevices(2);

        auth()->guard('web')->login($admin);

        $component = Livewire::test(GpsRouteReportPage::class)->assertSuccessful();

        expect($component->instance()->unitReports)->toHaveCount(2)
            ->and($component->instance()->data['selectedDeviceIds'])->toHaveCount(2);

        // El tope es una constante explícita del componente.
        expect(GpsRouteReportPage::MAX_UNITS)->toBe(30);

        auth()->guard('web')->logout();
    });
});

it('exporta una hoja de resumen y una hoja por unidad con datos', function () {
    $tenant = makeGroupReportTenant('gps-group-export');

    $tenant->run(function (): void {
        [, $devices] = makeGroupReportDevices(2);

        $service = app(GpsRouteReportService::class);
        $ids = array_map(fn (Device $device): string => $device->getKey(), $devices);

        $group = $service->buildGroupReport(
            $ids,
            now()->subDay()->timestamp * 1000,
            now()->addDay()->timestamp * 1000,
            'Hoy',
            GpsRouteReportPage::GROUP_DECIMATION_MS,
            includeRawPoints: true,
        );

        $sheets = (new GroupGpsTrackExport($group, $service))->sheets();

        // Resumen + una hoja por unidad.
        expect($sheets)->toHaveCount(3)
            ->and($sheets[0]->title())->toBe('Resumen')
            ->and($sheets[1]->title())->toBe($devices[0]->imei)
            ->and($sheets[2]->title())->toBe($devices[1]->imei);

        // Los puntos crudos vienen del mismo lote, sin reconsultar por unidad.
        expect($group->rawPointsByDevice)->toHaveCount(2);

        // La hoja de resumen incluye la fila de totales.
        $rows = $sheets[0]->collection();
        expect($rows->last()[0])->toBe('Exportado el')
            ->and($rows->contains(fn (array $row): bool => $row[0] === 'TOTAL'))->toBeTrue();
    });
});
