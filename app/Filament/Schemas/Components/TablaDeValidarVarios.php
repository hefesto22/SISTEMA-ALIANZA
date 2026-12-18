<?php

declare(strict_types=1);

namespace App\Filament\Schemas\Components;

use App\Enums\EstadoPedido;
use App\Filament\Resources\Pedidos\Actions\ValidarVariosAction;
use App\Models\Pedido;
use Filament\Forms\Components\ViewField;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Renderless;

/**
 * La tabla de los pedidos del modal de validar varios
 * (ValidarVariosAction::campoPedidos; vista
 * filament/pedidos/validar-varios-lista): un ViewField con el buscador de
 * "Agregar producto" del detalle de cada pedido, para mandarle al cliente
 * uno que no traía. Todo lo demás pasa en el navegador; al servidor solo va
 * la búsqueda (sin volver a dibujar el modal) y, al validar, lo agregado.
 */
class TablaDeValidarVarios extends ViewField
{
    /** @var list<int> Los pedidos de la tabla: solo de esos se busca. */
    protected array $pedidosDelModal = [];

    /**
     * @param list<int> $ids
     */
    public function pedidosDelModal(array $ids): static
    {
        $this->pedidosDelModal = $ids;

        return $this;
    }

    /**
     * Productos que se le pueden agregar a ese pedido
     * (ValidarVariosAction::paraAgregar): solo si es de la tabla, sigue
     * pendiente y el usuario lo puede validar (PedidoPolicy::validar).
     *
     * @return list<array<string, mixed>>
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function buscarProductos(int $pedido, string $buscar): array
    {
        $this->getLivewire()->skipRender();

        if (! in_array($pedido, $this->pedidosDelModal, true)) {
            return [];
        }

        $modelo = Pedido::query()->whereKey($pedido)->where('estado', EstadoPedido::Pendiente)->first();

        if (! $modelo instanceof Pedido || ! Gate::allows('validar', $modelo)) {
            return [];
        }

        return ValidarVariosAction::paraAgregar($modelo, $buscar);
    }
}
