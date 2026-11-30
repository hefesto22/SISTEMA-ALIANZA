<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Actions;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\AjustarExistencia;
use App\Filament\Support\Acceso;
use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Support\Busqueda;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * Conteo físico de un producto en una bodega: se escribe lo que hay de
 * cada presentación (cuántas CJ48, cuántas CJ32, cuántas UN sueltas) y la
 * existencia de cada una queda en eso, con el motivo (obligatorio: queda
 * en el kárdex como nota). Sirve para cuadrar un producto, dañados o
 * faltantes. Los costos no cambian.
 *
 * Está en Productos y precios (make(): el producto del renglón) y en el
 * Kárdex (buscando(): se busca el producto). El encargado ajusta su
 * bodega; administración escoge la bodega.
 */
final class AjustarExistenciaAction
{
    private const DESCRIPCION = 'Escriba lo que contó en la bodega de cada presentación (las cajas cerradas y las unidades sueltas aparte) y por qué cambia. Queda en el kárdex como ajuste por conteo, con el motivo; el costo no cambia.';

    public static function make(): Action
    {
        return Action::make('ajustarExistencia')
            ->label('Ajustar existencia')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->color('gray')
            ->visible(fn (): bool => Acceso::puede('AjustarExistencia:Producto'))
            ->modalHeading(fn (Producto $record): string => "Existencia · {$record->descripcion}")
            ->modalDescription(self::DESCRIPCION)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Guardar conteo')
            ->fillForm(fn (Producto $record): array => self::conteo($record, Acceso::veTodo() ? null : Acceso::usuario()?->bodega_id))
            ->schema(fn (Producto $record): array => [
                self::campoBodega(fn (Get $get): ?Producto => $record),
                self::hayAhora(fn (Get $get): ?Producto => $record),
                Grid::make(['default' => 2])->schema(self::campos($record)),
                self::motivo(),
            ])
            ->action(function (array $data, Producto $record): void {
                self::guardar($record, $data);
            });
    }

    /**
     * En el Kárdex: se busca el producto (por código o nombre) y se ajusta igual.
     */
    public static function buscando(): Action
    {
        $producto = fn (Get $get): ?Producto => self::producto($get('producto_id'));

        return Action::make('ajustarProducto')
            ->label('Ajustar un producto')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->color('gray')
            ->visible(fn (): bool => Acceso::puede('AjustarExistencia:Producto'))
            ->modalHeading('Ajustar la existencia de un producto')
            ->modalDescription(self::DESCRIPCION)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Guardar conteo')
            ->fillForm(fn (): array => ['bodega_id' => Acceso::veTodo() ? null : Acceso::usuario()?->bodega_id, 'producto_id' => null, 'conteo' => [], 'nota' => null])
            ->schema([
                self::campoBodega($producto),
                Select::make('producto_id')
                    ->label('Producto')
                    ->placeholder('Busque por código o nombre')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => self::buscar($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => self::producto($value)?->descripcion)
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                        $elegido = self::producto($state);
                        $set('conteo', $elegido === null ? [] : self::conteo($elegido, self::bodegaDe(Acceso::veTodo() ? $get('bodega_id') : Acceso::usuario()?->bodega_id))['conteo']);
                    }),
                self::hayAhora($producto)->visible(fn (Get $get): bool => self::producto($get('producto_id')) !== null),
                Grid::make(['default' => 2])->schema(fn (Get $get): array => ($elegido = self::producto($get('producto_id'))) === null ? [] : self::campos($elegido)),
                self::motivo(),
            ])
            ->action(function (array $data): void {
                $elegido = self::producto($data['producto_id'] ?? null);

                if ($elegido !== null) {
                    self::guardar($elegido, $data);
                }
            });
    }

    /**
     * La bodega (solo administración la escoge): al cambiarla, el conteo se
     * llena con lo que hay en esa.
     *
     * @param Closure(Get): ?Producto $producto
     */
    private static function campoBodega(Closure $producto): Select
    {
        return Select::make('bodega_id')
            ->label('Bodega')
            ->options(fn (): array => Bodega::query()->activas()->orderBy('nombre')->pluck('nombre', 'id')->all())
            ->required()
            ->live()
            ->afterStateUpdated(function (mixed $state, Get $get, Set $set) use ($producto): void {
                $elegido = $producto($get);

                if ($elegido !== null) {
                    $set('conteo', self::conteo($elegido, self::bodegaDe($state))['conteo']);
                }
            })
            ->visible(Acceso::veTodo());
    }

    /**
     * Lo que hay ahora del producto en la bodega ("2 CJ48 · 5 UN").
     *
     * @param Closure(Get): ?Producto $producto
     */
    private static function hayAhora(Closure $producto): TextEntry
    {
        return TextEntry::make('hay')
            ->label('Hay ahora')
            ->state(function (Get $get) use ($producto): string {
                $elegido = $producto($get);
                $bodegaId = self::bodegaDe(Acceso::veTodo() ? $get('bodega_id') : Acceso::usuario()?->bodega_id);

                return match (true) {
                    $elegido === null  => '',
                    $bodegaId === null => 'Escoja la bodega',
                    default            => $elegido->existenciaPorPresentacion(Existencia::porPresentacion($bodegaId, $elegido->id)),
                };
            });
    }

    /**
     * Un campo por presentación: lo que se contó.
     *
     * @return list<TextInput>
     */
    private static function campos(Producto $producto): array
    {
        return array_map(
            fn (Presentacion $presentacion): TextInput => TextInput::make("conteo.{$presentacion->id}")
                ->label(self::etiqueta($presentacion, $producto->presentaciones->count() > 1))
                ->numeric()
                ->integer()
                ->minValue(0)
                ->required(),
            self::presentaciones($producto),
        );
    }

    /**
     * Por qué cambia (obligatorio: queda en el kárdex).
     */
    private static function motivo(): TextInput
    {
        return TextInput::make('nota')
            ->label('Motivo')
            ->placeholder('Ej. Conteo de fin de mes, producto dañado, faltante')
            ->required()
            ->maxLength(255);
    }

    /**
     * Deja cada presentación en lo contado (todo o nada) y avisa qué cambió.
     *
     * @param array<string, mixed> $data
     */
    private static function guardar(Producto $producto, array $data): void
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return;
        }

        $bodegaId = self::bodegaDe($usuario->veTodasLasBodegas() ? ($data['bodega_id'] ?? null) : $usuario->bodega_id);

        if ($bodegaId === null) {
            Notification::make()->title('Su usuario no tiene bodega asignada')->danger()->send();

            return;
        }

        $contado = is_array($data['conteo'] ?? null) ? $data['conteo'] : [];
        $nota = is_string($data['nota'] ?? null) ? $data['nota'] : null;
        $antes = Existencia::porPresentacion($bodegaId, $producto->id);
        $cambios = 0;

        try {
            DB::transaction(function () use ($producto, $contado, $bodegaId, $usuario, $nota, &$cambios): void {
                foreach (self::presentaciones($producto) as $presentacion) {
                    if (! array_key_exists($presentacion->id, $contado)) {
                        continue;
                    }

                    if (app(AjustarExistencia::class)->ejecutar($bodegaId, $presentacion, self::entero($contado[$presentacion->id]), $usuario, $nota) !== null) {
                        $cambios++;
                    }
                }
            });
        } catch (ReglaNegocioException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $despues = $producto->existenciaPorPresentacion(Existencia::porPresentacion($bodegaId, $producto->id));

        Notification::make()
            ->title($cambios === 0 ? 'No cambió: ya había eso' : 'Existencia ajustada')
            ->body($producto->descripcion.': '.($cambios === 0 ? $despues : $producto->existenciaPorPresentacion($antes).' → '.$despues))
            ->success()
            ->send();
    }

    /**
     * Para el buscador: hasta 30 productos por código o nombre ("J1 · JABON …").
     *
     * @return array<int, string>
     */
    private static function buscar(string $texto): array
    {
        return Busqueda::en(Producto::query(), ['productos.codigo', 'productos.descripcion'], $texto)
            ->orderByDesc('activo')
            ->orderBy('descripcion')
            ->limit(30)
            ->get(['id', 'codigo', 'descripcion'])
            ->mapWithKeys(fn (Producto $producto): array => [$producto->id => "{$producto->codigo} · {$producto->descripcion}"])
            ->all();
    }

    private static function producto(mixed $id): ?Producto
    {
        return is_numeric($id) && (int) $id > 0 ? Producto::query()->with('presentaciones.unidadMedida')->find((int) $id) : null;
    }

    /**
     * Las que se cuentan: las que se venden y las que todavía tienen algo en
     * alguna bodega (para poder dejarlas en 0), la más grande primero.
     *
     * @return list<Presentacion>
     */
    private static function presentaciones(Producto $producto): array
    {
        $producto->loadMissing('presentaciones.unidadMedida');
        $conExistencia = Existencia::query()->where('producto_id', $producto->id)->where('cantidad', '!=', 0)->pluck('presentacion_id')->all();

        return array_values($producto->presentaciones
            ->filter(fn (Presentacion $presentacion): bool => $presentacion->activo || in_array($presentacion->id, $conExistencia, true))
            ->sortByDesc('contenido')
            ->all());
    }

    /**
     * "Cajas de 48 (CJ48)", "Unidades sueltas (UN)".
     */
    private static function etiqueta(Presentacion $presentacion, bool $varias): string
    {
        return mb_ucfirst($presentacion->palabra(2)).($presentacion->es_base && $varias ? ' sueltas' : '')." ({$presentacion->sigla()})";
    }

    /**
     * Lo que hay hoy de cada presentación en la bodega, para llenar el conteo.
     *
     * @return array{bodega_id: int|null, conteo: array<int, int>, nota: null}
     */
    private static function conteo(Producto $producto, ?int $bodegaId): array
    {
        $hay = $bodegaId === null ? [] : Existencia::porPresentacion($bodegaId, $producto->id);
        $conteo = [];

        foreach (self::presentaciones($producto) as $presentacion) {
            $conteo[$presentacion->id] = max(0, $hay[$presentacion->id] ?? 0);
        }

        return [
            'bodega_id' => $bodegaId,
            'conteo'    => $conteo,
            'nota'      => null,
        ];
    }

    private static function bodegaDe(mixed $valor): ?int
    {
        return is_numeric($valor) && (int) $valor > 0 ? (int) $valor : null;
    }

    private static function entero(mixed $valor): int
    {
        return is_numeric($valor) ? max(0, (int) $valor) : 0;
    }
}
