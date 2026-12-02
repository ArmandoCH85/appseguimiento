<?php

declare(strict_types=1);

namespace App\Filament\Tenant\Resources;

use App\Filament\Tenant\Resources\GpsTrackResource\Pages;
use App\Models\Tenant\Device;
use App\Models\Tenant\GpsTrack;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

class GpsTrackResource extends Resource
{
    protected static ?string $model = GpsTrack::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    protected static string|\UnitEnum|null $navigationGroup = 'Monitoreo GPS';

    protected static ?string $navigationLabel = 'Rastreo GPS';

    protected static ?string $modelLabel = 'Punto GPS';

    protected static ?string $pluralModelLabel = 'Rastreo GPS';

    public static function shouldRegisterNavigation(): bool
    {
        return auth()->user()?->hasPermissionTo('devices.view') ?? false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('device.imei')
                    ->label('Dispositivo')
                    ->icon('heroicon-m-device-phone-mobile')
                    ->description(fn (GpsTrack $record): string => $record->device?->user?->name ?? 'Sin usuario asignado')
                    ->searchable()
                    ->copyable()
                    ->sortable(),

                TextColumn::make('latitude')
                    ->label('Coordenadas')
                    ->icon('heroicon-m-map-pin')
                    ->formatStateUsing(fn (string $state): string => number_format((float) $state, 6))
                    ->description(fn (GpsTrack $record): string => 'Lng: ' . number_format((float) $record->longitude, 6))
                    ->copyable()
                    ->copyableState(fn (GpsTrack $record): string => "{$record->latitude},{$record->longitude}"),

                TextColumn::make('accuracy')
                    ->label('Precisión')
                    ->icon('heroicon-m-signal')
                    ->formatStateUsing(fn (int $state): string => "{$state} m")
                    ->badge()
                    ->color(fn (int $state): string => match (true) {
                        $state <= 20  => 'success',
                        $state <= 100 => 'warning',
                        default       => 'danger',
                    })
                    ->sortable(),

                TextColumn::make('time')
                    ->label('Hora GPS')
                    ->icon('heroicon-m-clock')
                    ->formatStateUsing(fn (int $state): string => Carbon::createFromTimestampMs($state)->setTimezone('America/Lima')->format('d/m/Y H:i:s'))
                    ->description(fn (GpsTrack $record): string => Carbon::createFromTimestampMs($record->time)->setTimezone('America/Lima')->diffForHumans())
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Registrado')
                    ->icon('heroicon-m-server')
                    ->dateTime('d/m/Y H:i:s', timezone: 'America/Lima')
                    ->description(fn (GpsTrack $record): string => $record->created_at->setTimezone('America/Lima')->diffForHumans())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordUrl(
                fn (GpsTrack $record): ?string => static::mapsUrl($record),
                shouldOpenInNewTab: true,
            )
            ->filters([
                SelectFilter::make('device_id')
                    ->label('Dispositivo')
                    ->options(fn (): array => Device::query()
                        ->with('user')
                        ->get()
                        ->mapWithKeys(fn (Device $d) => [$d->id => $d->imei . ($d->user ? ' · ' . $d->user->name : '')])
                        ->all()
                    )
                    ->searchable()
                    ->preload(),

                Filter::make('time_range')
                    ->label('Rango de tiempo')
                    ->form([
                        DatePicker::make('desde')
                            ->label('Desde')
                            ->native(false),
                        DatePicker::make('hasta')
                            ->label('Hasta')
                            ->native(false),
                    ])
                    ->query(function ($query, array $data) {
                        return $query
                            ->when($data['desde'] ?? null, function ($q, $date) {
                                $q->where('time', '>=', now()->parse($date)->startOfDay()->timestamp * 1000);
                            })
                            ->when($data['hasta'] ?? null, function ($q, $date) {
                                $q->where('time', '<=', now()->parse($date)->endOfDay()->timestamp * 1000);
                            });
                    }),
            ])
            ->actions([
                Action::make('view_in_maps')
                    ->label('Ver en mapa')
                    ->icon('heroicon-o-map-pin')
                    ->url(fn (GpsTrack $record): ?string => static::mapsUrl($record))
                    ->openUrlInNewTab()
                    ->extraAttributes(['rel' => 'noopener noreferrer'])
                    ->disabled(fn (GpsTrack $record): bool => static::mapsUrl($record) === null)
                    ->tooltip(fn (GpsTrack $record): ?string => static::mapsUrl($record) === null
                        ? 'Sin coordenadas registradas'
                        : null),
            ])
            ->defaultSort('time', 'desc');
    }

    /**
     * URL de Google Maps para un punto GPS.
     * Devuelve null si el registro no tiene coordenadas utilizables.
     */
    private static function mapsUrl(GpsTrack $record): ?string
    {
        // Se leen los valores crudos de la base de datos: el cast decimal:8
        // lanza excepción si el valor viniera vacío o no numérico.
        $latitude = $record->getRawOriginal('latitude');
        $longitude = $record->getRawOriginal('longitude');

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return null;
        }

        return sprintf('https://www.google.com/maps?q=%s,%s', $latitude, $longitude);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGpsTracks::route('/'),
        ];
    }
}
