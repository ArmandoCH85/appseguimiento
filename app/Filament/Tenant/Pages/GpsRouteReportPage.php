<?php

declare(strict_types=1);

namespace App\Filament\Tenant\Pages;

use App\Dto\DeviceRouteReport;
use App\Dto\GroupRouteReport;
use App\Exports\GroupGpsTrackExport;
use App\Models\Tenant\Device;
use App\Services\GpsRouteReportService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Reporte de Recorrido en modo grupal.
 *
 * Genera el recorrido de varias unidades en un solo reporte con una cantidad
 * fija de consultas (3), sin importar cuántas unidades se incluyan: los datos
 * se piden por lote y se agrupan en memoria (ver GpsTrackReportRepository).
 */
class GpsRouteReportPage extends Page
{
    /** Tope de unidades por reporte, para no saturar la base ni la memoria. */
    public const MAX_UNITS = 30;

    /** Decimación del trazo grupal: 1 punto cada 5 minutos. */
    public const GROUP_DECIMATION_MS = 300_000;

    /** Decimación del detalle de una unidad: 1 punto por minuto. */
    public const DETAIL_DECIMATION_MS = 60_000;

    protected static ?string $resource = null;

    protected string $view = 'filament.tenant.pages.gps-route-report';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map';

    protected static string|\UnitEnum|null $navigationGroup = 'Monitoreo GPS';

    protected static ?string $navigationLabel = 'Reporte de Recorrido';

    protected static ?string $title = 'Reporte de Recorrido';

    protected static ?int $navigationSort = 11;

    protected Width|string|null $maxContentWidth = Width::Full;

    public ?array $data = [];

    // ---- Estado del reporte grupal
    public bool $reportGenerated = false;

    public int $pointsCount = 0;

    public string $distanceFormatted = '0 m';

    public string $durationFormatted = '0min';

    /** @var array<int, array<string, mixed>> Filas de la tabla resumen por unidad. */
    public array $unitReports = [];

    /** @var array<int, array<string, mixed>> Rutas del mapa (una polilínea por unidad). */
    public array $mapRoutes = [];

    /** @var array<string, mixed> Totales consolidados del grupo. */
    public array $groupTotals = [];

    /** Unidad seleccionada para ver su detalle; null = vista grupal. */
    public ?string $detailDeviceId = null;

    public ?string $detailLabel = null;

    /** El período abarca un único día: en la tabla alcanza con la hora. */
    public bool $singleDayPeriod = true;

    // ---- Puntos del reproductor (sólo cuando hay una unidad en foco)
    public array $mapPoints = [];

    public array $reportSegments = [];

    /** Aviso cuando la flota supera el tope del reporte. */
    public ?string $capNotice = null;

    private ?array $deviceOptionsCache = null;

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $today = now()->setTimezone('America/Lima')->format('Y-m-d');

        $this->form->fill([
            'selectedDeviceIds' => $this->defaultDeviceIds(),
            'dateFilter' => 'today',
            'startDate' => $today,
            'endDate' => $today,
        ]);

        // El reporte se genera al entrar: "Todas las unidades" ya está seleccionado.
        $this->generateReport();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Filtros del Reporte')
                    ->icon('heroicon-o-map')
                    ->schema([
                        Grid::make()
                            ->columns([
                                'default' => 1,
                                'sm' => 2,
                                'lg' => 4,
                            ])
                            ->schema([
                                Select::make('selectedDeviceIds')
                                    ->label('Unidades')
                                    ->columnSpan([
                                        'default' => 1,
                                        'sm' => 2,
                                        'lg' => 2,
                                    ])
                                    ->multiple()
                                    ->searchable()
                                    ->placeholder('Todas las unidades')
                                    ->helperText(fn (): ?string => $this->capNotice)
                                    ->live()
                                    ->afterStateUpdated(fn () => $this->generateReport())
                                    ->options(fn (): array => $this->getDeviceOptions())
                                    ->getOptionLabelUsing(fn ($value): ?string => $this->getDeviceLabel((string) $value))
                                    ->getSearchResultsUsing(fn (string $search): array => $this->searchDevices($search))
                                    ->optionsLimit(50),

                                Select::make('dateFilter')
                                    ->label('Período')
                                    ->columnSpan(1)
                                    ->options([
                                        'today' => 'Hoy',
                                        'yesterday' => 'Ayer',
                                        'custom' => 'Personalizado',
                                    ])
                                    ->default('today')
                                    ->live()
                                    ->afterStateUpdated(fn () => $this->generateReport())
                                    ->required(),

                                DatePicker::make('startDate')
                                    ->label('Fecha inicio')
                                    ->columnSpan(1)
                                    ->visible(fn (callable $get): bool => $get('dateFilter') === 'custom')
                                    ->required(fn (callable $get): bool => $get('dateFilter') === 'custom')
                                    ->live()
                                    ->afterStateUpdated(fn () => $this->generateReport()),

                                DatePicker::make('endDate')
                                    ->label('Fecha fin')
                                    ->columnSpan(1)
                                    ->visible(fn (callable $get): bool => $get('dateFilter') === 'custom')
                                    ->required(fn (callable $get): bool => $get('dateFilter') === 'custom')
                                    ->live()
                                    ->afterStateUpdated(fn () => $this->generateReport()),
                            ]),
                    ]),
            ]);
    }

    public function generateReport(): void
    {
        $data = $this->form->getState();

        $deviceIds = $this->resolveDeviceIds($data['selectedDeviceIds'] ?? []);

        if ($deviceIds === []) {
            $this->clearReport();

            return;
        }

        $this->singleDayPeriod = in_array($data['dateFilter'] ?? 'today', ['today', 'yesterday'], true);

        [$startTimeMs, $endTimeMs] = $this->getTimeRange($data);

        $group = $this->getReportService()->buildGroupReport(
            $deviceIds,
            $startTimeMs,
            $endTimeMs,
            $this->getPeriodLabel($data),
            self::GROUP_DECIMATION_MS,
        );

        $this->applyGroupReport($group);
    }

    /**
     * Aplica el DTO grupal al estado del componente (una sola vez, sin reconsultar).
     */
    private function applyGroupReport(GroupRouteReport $group): void
    {
        $this->unitReports = $group->tableRows();
        $this->mapRoutes = $group->mapRoutes();
        $this->groupTotals = $group->totals();
        $this->pointsCount = $group->pointsCount;
        $this->distanceFormatted = $group->distanceHuman;
        // A nivel grupal la duración útil es la ventana con actividad, no la suma por unidad.
        $this->durationFormatted = $group->spanHuman;
        $this->reportGenerated = true;
        $this->detailDeviceId = null;
        $this->detailLabel = null;
        $this->mapPoints = [];
        $this->reportSegments = [];

        $unitsWithData = $group->unitsWithData();

        // Una sola unidad en foco: se muestra su recorrido con el reproductor.
        if ($group->unitsRequested === 1 && count($unitsWithData) === 1) {
            $this->focusUnit($unitsWithData[0]);

            return;
        }

        $this->dispatch('gps-report-group', routes: $this->mapRoutes);
    }

    /**
     * Ver el detalle de una unidad: 3 consultas dirigidas a esa unidad.
     */
    public function selectUnit(string $deviceId): void
    {
        $data = $this->form->getState();
        [$startTimeMs, $endTimeMs] = $this->getTimeRange($data);

        $report = $this->getReportService()->buildGroupReport(
            [$deviceId],
            $startTimeMs,
            $endTimeMs,
            $this->getPeriodLabel($data),
            self::DETAIL_DECIMATION_MS,
        );

        $unit = $report->units[0] ?? null;

        if ($unit === null) {
            return;
        }

        $this->focusUnit($unit);
    }

    /**
     * Vuelve a la vista grupal sin consultar la base de datos.
     */
    public function showGroup(): void
    {
        $this->detailDeviceId = null;
        $this->detailLabel = null;
        $this->mapPoints = [];
        $this->reportSegments = [];

        $this->dispatch('gps-report-group', routes: $this->mapRoutes);
    }

    private function focusUnit(DeviceRouteReport $unit): void
    {
        $this->detailDeviceId = $unit->deviceId;
        $this->detailLabel = $unit->label();
        $this->mapPoints = $unit->mapPoints;
        $this->reportSegments = $unit->segments;

        $this->dispatch('gps-report-generated', points: $this->mapPoints, segments: $this->reportSegments);
    }

    private function clearReport(): void
    {
        $this->unitReports = [];
        $this->mapRoutes = [];
        $this->groupTotals = [];
        $this->mapPoints = [];
        $this->reportSegments = [];
        $this->pointsCount = 0;
        $this->distanceFormatted = '0 m';
        $this->durationFormatted = '0min';
        $this->reportGenerated = false;
        $this->detailDeviceId = null;
        $this->detailLabel = null;

        $this->dispatch('gps-report-group', routes: []);
    }

    public function exportToExcel(): ?BinaryFileResponse
    {
        $data = $this->form->getState();
        $deviceIds = $this->resolveDeviceIds($data['selectedDeviceIds'] ?? []);

        if ($deviceIds === []) {
            return null;
        }

        [$startTimeMs, $endTimeMs] = $this->getTimeRange($data);

        // Una sola pasada: incluye los puntos crudos necesarios para las hojas por unidad.
        $group = $this->getReportService()->buildGroupReport(
            $deviceIds,
            $startTimeMs,
            $endTimeMs,
            $this->getPeriodLabel($data),
            self::GROUP_DECIMATION_MS,
            includeRawPoints: true,
        );

        if (! $group->hasData()) {
            return null;
        }

        $fileName = 'recorrido_'
            . ($group->unitsWithData === 1 ? $group->units[0]->imei : 'grupal_' . $group->unitsWithData . '_unidades')
            . '_' . now()->format('Y-m-d_His') . '.xlsx';

        return Excel::download(new GroupGpsTrackExport($group, $this->getReportService()), $fileName);
    }

    public function goToMap(): void
    {
        $this->showGroup();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->hasPermissionTo('devices.view') ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function getTitle(): string
    {
        return 'Reporte de Recorrido';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generateReport')
                ->label('Generar Reporte')
                ->icon('heroicon-m-magnifying-glass')
                ->color('primary')
                ->action(fn () => $this->generateReport()),

            Action::make('exportToExcel')
                ->label('Exportar Excel')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('success')
                ->outlined()
                ->action(fn () => $this->exportToExcel())
                ->visible(fn () => $this->reportGenerated && $this->pointsCount > 0),

            Action::make('showGroup')
                ->label('Ver todas')
                ->icon('heroicon-m-map')
                ->color('gray')
                ->outlined()
                ->action(fn () => $this->showGroup())
                ->visible(fn () => $this->detailDeviceId !== null && count($this->mapRoutes) > 1),
        ];
    }

    /**
     * Unidades seleccionadas; si no hay ninguna, se asume "todas" (con tope).
     *
     * @param  array<int, string>  $selected
     * @return array<int, string>
     */
    private function resolveDeviceIds(array $selected): array
    {
        $selected = array_values(array_filter($selected, fn ($id): bool => filled($id)));

        if ($selected === []) {
            return $this->defaultDeviceIds();
        }

        if (count($selected) > self::MAX_UNITS) {
            $this->capNotice = 'Se muestran las primeras ' . self::MAX_UNITS . ' unidades seleccionadas.';
            $selected = array_slice($selected, 0, self::MAX_UNITS);
        }

        return $selected;
    }

    /**
     * IDs por defecto: todas las unidades, limitadas al tope del reporte.
     *
     * @return array<int, string>
     */
    private function defaultDeviceIds(): array
    {
        $query = Device::query()->select('id', 'imei')->orderBy('imei');
        $total = (int) $query->count();

        $ids = $query->limit(self::MAX_UNITS)->pluck('id')->all();

        $this->capNotice = $total > self::MAX_UNITS
            ? 'Mostrando ' . self::MAX_UNITS . ' de ' . $total . ' unidades. Acotá la selección o el período.'
            : null;

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function getPeriodLabel(array $data): string
    {
        return match ($data['dateFilter'] ?? 'today') {
            'yesterday' => 'Ayer (' . now()->setTimezone('America/Lima')->subDay()->format('d/m/Y') . ')',
            'custom' => ($data['startDate'] ?? '') . ' → ' . ($data['endDate'] ?? ''),
            default => 'Hoy (' . now()->setTimezone('America/Lima')->format('d/m/Y') . ')',
        };
    }

    private function getDeviceLabel(string $deviceId): ?string
    {
        $device = Device::query()
            ->select('id', 'imei', 'user_id')
            ->with('user:id,name')
            ->find($deviceId);

        if (! $device) {
            return null;
        }

        return $this->deviceLabel($device);
    }

    private function searchDevices(string $search): array
    {
        return Device::query()
            ->select('id', 'imei', 'user_id')
            ->with('user:id,name')
            ->where('imei', 'like', "%{$search}%")
            ->orWhereHas('user', fn ($query) => $query->where('name', 'like', "%{$search}%"))
            ->orderBy('imei')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Device $device): array => [$device->id => $this->deviceLabel($device)])
            ->all();
    }

    private function getDeviceOptions(): array
    {
        if ($this->deviceOptionsCache !== null) {
            return $this->deviceOptionsCache;
        }

        return $this->deviceOptionsCache = Device::query()
            ->select('id', 'imei', 'user_id')
            ->with('user:id,name')
            ->orderBy('imei')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Device $device): array => [$device->id => $this->deviceLabel($device)])
            ->all();
    }

    private function deviceLabel(Device $device): string
    {
        return "{$device->imei}  ·  " . ($device->user?->name ?? 'Sin asignar');
    }

    private function getReportService(): GpsRouteReportService
    {
        static $service;

        return $service ??= app(GpsRouteReportService::class);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: int}
     */
    private function getTimeRange(array $data): array
    {
        $tz = 'America/Lima';
        $dateFilter = $data['dateFilter'] ?? 'today';
        $startDate = $data['startDate'] ?? null;
        $endDate = $data['endDate'] ?? null;

        return match ($dateFilter) {
            'yesterday' => (function () use ($tz): array {
                $yesterday = now()->setTimezone($tz)->subDay()->startOfDay();

                return [
                    (int) $yesterday->copy()->timestamp * 1000,
                    (int) $yesterday->copy()->endOfDay()->timestamp * 1000,
                ];
            })(),
            'custom' => (function () use ($tz, $startDate, $endDate): array {
                if (! $startDate || ! $endDate) {
                    $now = now()->setTimezone($tz);

                    return [(int) $now->startOfDay()->timestamp * 1000, (int) $now->endOfDay()->timestamp * 1000];
                }

                $start = Carbon::createFromFormat('Y-m-d', $startDate, $tz)->startOfDay();
                $end = Carbon::createFromFormat('Y-m-d', $endDate, $tz)->endOfDay();

                if ($end < $start) {
                    [$start, $end] = [$end, $start];
                }

                return [
                    (int) $start->timestamp * 1000,
                    (int) $end->timestamp * 1000,
                ];
            })(),
            default => (function () use ($tz): array {
                $today = now()->setTimezone($tz)->startOfDay();

                return [
                    (int) $today->copy()->timestamp * 1000,
                    (int) $today->copy()->endOfDay()->timestamp * 1000,
                ];
            })(),
        };
    }
}
