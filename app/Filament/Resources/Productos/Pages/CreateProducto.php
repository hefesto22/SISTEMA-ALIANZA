<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Productos\GuardarPresentaciones;
use App\Domain\Productos\SoloEnSuBodega;
use App\Enums\MotivoCambioPrecio;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Resources\Productos\Schemas\ProductoForm;
use App\Filament\Support\Acceso;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

/**
 * Producto nuevo. El que crea administración se vende en todas las bodegas;
 * el que crea un encargado, solo en la suya (SoloEnSuBodega; 2026-12-29).
 * Queda quién lo creó (productos.created_by). Un precio escrito queda fijo,
 * como en "Actualizar precio".
 */
class CreateProducto extends CreateRecord
{
    protected static string $resource = ProductoResource::class;

    public function getSubheading(): string
    {
        $bodega = self::suBodega();

        return 'Antes de crearlo, búsquelo en Productos y precios por su código y por su nombre. Si ya está, no lo cree otra vez: enciéndale «Se vende».'
            .($bodega === null ? '' : ' Lo que usted cree queda a su nombre y a la venta solo en '.ProductoResource::nombreDePrecios($bodega).'.');
    }

    /**
     * La bodega del encargado; null para administración.
     */
    private static function suBodega(): ?int
    {
        return Acceso::veTodo() ? null : Acceso::usuario()?->bodega_id;
    }

    /**
     * El stock infinito que pide un encargado es solo de su bodega (lo pone
     * afterCreate): el del producto vale en todas.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return Acceso::veTodo() ? $data : [...$data, 'stock_infinito' => false];
    }

    /**
     * Antes de crear: que las presentaciones no se repitan y traigan 2 o más,
     * y que el encargado tenga su bodega (ahí se va a vender).
     */
    protected function beforeCreate(): void
    {
        if (! Acceso::veTodo() && self::suBodega() === null) {
            Notification::make()->title('Su usuario no tiene bodega: pídale a administración que se la ponga.')->danger()->send();

            $this->halt();
        }

        $datos = $this->data ?? [];
        $error = GuardarPresentaciones::revisar((int) ($datos['unidad_medida_id'] ?? 0), ProductoForm::otras($datos));

        if ($error !== null) {
            Notification::make()->title($error)->danger()->send();

            $this->halt();
        }
    }

    /**
     * Con el producto ya creado se guardan sus presentaciones y, si se
     * escribió un costo o algún precio, se cargan por la misma puerta de
     * siempre para que el historial arranque desde aquí.
     *
     * Cada presentación queda con el costo que se le escribió (con ISV, de
     * la presentación completa → sin ISV); las que no lo traen, con uno
     * estimado por unidad (el de la base si se escribió; si no, el más alto
     * por unidad de las otras) × lo que traen, hasta su primera compra. Un
     * precio escrito es el de esa presentación; las demás salen de su costo
     * con el % de utilidad (sin costo, quedan sin precio hasta la primera
     * compra). El de un encargado queda solo en su bodega.
     */
    protected function afterCreate(): void
    {
        /** @var Producto $producto */
        $producto = $this->getRecord();
        $datos = $this->data ?? [];
        $otras = ProductoForm::otras($datos);

        /** @var User|null $usuario */
        $usuario = Auth::user();

        try {
            $guardadas = app(GuardarPresentaciones::class)->ejecutar($producto, (bool) ($datos['base_activa'] ?? true), $otras);

            /** @var list<array{presentacion: Presentacion, costo: float|null, precio: float|null}> $filas */
            $filas = [[
                'presentacion' => $guardadas['base'],
                'costo'        => ProductoForm::monto($datos['base_costo'] ?? null),
                'precio'       => ProductoForm::monto($datos['base_precio'] ?? null),
            ]];

            foreach ($guardadas['otras'] as $i => $presentacion) {
                $filas[] = ['presentacion' => $presentacion, 'costo' => $otras[$i]['costo'], 'precio' => $otras[$i]['precio']];
            }

            $costos = self::costos($filas, $producto->gravado);
            $precios = [];

            foreach ($filas as $fila) {
                if ($fila['precio'] !== null) {
                    $precios[$fila['presentacion']->id] = ['precio' => CalculadoraPrecio::aUnidadSinIsv($fila['precio'], $producto->gravado), 'fijo' => true];
                }
            }

            if ($costos !== [] || $precios !== []) {
                $producto->refresh();

                app(ActualizarPrecioProducto::class)->ejecutar(
                    $producto,
                    MotivoCambioPrecio::Compra,
                    $usuario,
                    $precios,
                    'Producto nuevo',
                    $costos,
                );
            }
        } catch (ReglaNegocioException $e) {
            Notification::make()->title('El producto se creó, pero falta revisar sus presentaciones o precios')->body($e->getMessage())->warning()->send();
        }

        $bodega = self::suBodega();

        if ($bodega !== null && $usuario !== null) {
            app(SoloEnSuBodega::class)->dejar($producto, $bodega, (bool) ($datos['stock_infinito'] ?? false), $usuario);
        }
    }

    /**
     * El costo sin ISV de cada presentación. Es uno por unidad: el de la base
     * si se escribió; si no, el más alto por unidad de los escritos (para no
     * quedar por debajo del costo), × lo que trae cada una. [] si no se
     * escribió ninguno.
     *
     * @param list<array{presentacion: Presentacion, costo: float|null, precio: float|null}> $filas
     *
     * @return array<int, float>
     */
    private static function costos(array $filas, bool $gravado): array
    {
        $escritos = [];
        $porUnidad = [];

        foreach ($filas as $fila) {
            if ($fila['costo'] !== null) {
                $presentacion = $fila['presentacion'];
                $escritos[$presentacion->id] = CalculadoraPrecio::aUnidadSinIsv((float) $fila['costo'], $gravado);
                $porUnidad[$presentacion->es_base ? 'base' : $presentacion->id] = $escritos[$presentacion->id] / max(1, $presentacion->contenido);
            }
        }

        if ($escritos === []) {
            return [];
        }

        $referencia = $porUnidad['base'] ?? max($porUnidad);
        $costos = [];

        foreach ($filas as $fila) {
            $presentacion = $fila['presentacion'];
            $costos[$presentacion->id] = round($referencia * max(1, $presentacion->contenido), 4);
        }

        return $costos;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
