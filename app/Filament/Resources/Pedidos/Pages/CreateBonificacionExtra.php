<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Pages;

use App\Domain\Pedidos\BonificacionExtra;
use App\Filament\Support\Acceso;
use Filament\Notifications\Notification;

/**
 * Pedidos → «Bonificación extra»: el mismo formulario de la preventa, pero
 * va a nombre del vendedor de bonificaciones (Usuarios) y todo sale en
 * L 0.00 (BonificacionExtra). Sin crédito ni descuento. Solo bodega y
 * administración.
 */
class CreateBonificacionExtra extends CreatePedido
{
    protected static ?string $title = 'Bonificación extra';

    public static function canAccess(array $parameters = []): bool
    {
        return parent::canAccess($parameters) && Acceso::usuario() !== null && ! Acceso::esVendedor();
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = parent::mutateFormDataBeforeCreate($data);
        $vendedor = BonificacionExtra::vendedor($data['vendedor_id'] ?? null);

        if ($vendedor === null) {
            Notification::make()
                ->title('Falta el vendedor de bonificaciones extra')
                ->body('Márquelo en Usuarios («Vendedor de bonificaciones extra»).')
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
        }

        return [
            ...$data,
            'vendedor_id'                  => $vendedor?->id,
            'bonificacion_extra'           => true,
            'a_credito'                    => false,
            'en_bodega'                    => false,
            'se_lo_lleva'                  => false,
            'fuera_de_ruta'                => false,
            'descuento_mayoreo_porcentaje' => 0,
            'descuento_proveedor_id'       => null,
        ];
    }
}
