<?php

namespace Tests\Feature\Users;

use App\Livewire\Users\UserTable;
use App\Models\Location;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DeleteUserWithRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_si_el_usuario_tiene_registros_a_su_nombre_el_aviso_es_claro_y_no_se_borra(): void
    {
        $admin = User::factory()->admin()->create();
        $empleado = User::factory()->staff()->create();

        // Solo creó un traspaso de stock: no lo frena ninguna regla de UserService, lo frena la clave foránea.
        $w = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM', 'is_default' => true]);
        $a = Location::create(['name' => 'Tienda', 'code' => 'TDA', 'warehouse_id' => $w->id, 'is_default' => true]);
        $b = Location::create(['name' => 'Depósito', 'code' => 'DEP', 'warehouse_id' => $w->id]);
        StockTransfer::create([
            'reference' => 'TR-1', 'from_location_id' => $a->id, 'to_location_id' => $b->id,
            'status' => 'draft', 'created_by' => $empleado->id,
        ]);

        $this->actingAs($admin);
        Livewire::test(UserTable::class)
            ->call('delete', $empleado->id)
            ->assertDispatched('toast', fn ($name, $params) => $params['type'] === 'error'
                && $params['message'] === 'No se puede eliminar: este usuario tiene registros a su nombre en el sistema.'
                && ! str_contains($params['message'], 'SQLSTATE'));

        $this->assertDatabaseHas('users', ['id' => $empleado->id]);
    }
}
