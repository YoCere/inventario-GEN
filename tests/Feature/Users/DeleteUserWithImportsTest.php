<?php

namespace Tests\Feature\Users;

use App\Models\ProductImportBatch;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeleteUserWithImportsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    private function lote(User $autor, array $extra = []): ProductImportBatch
    {
        return ProductImportBatch::create(array_merge([
            'user_id' => $autor->id,
            'source_name' => 'productos.xlsx',
            'status' => ProductImportBatch::APLICADO,
            'summary' => ['creados' => 1],
            'effects' => ['creados' => [], 'aumentos' => [], 'categorias' => []],
        ], $extra));
    }

    public function test_no_borra_a_quien_importo_productos_y_avisa_con_mensaje_claro(): void
    {
        $empleado = User::factory()->staff()->create();
        $this->lote($empleado);

        try {
            app(UserService::class)->deleteUser($empleado);
            $this->fail('Debió lanzar ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('importó productos', $e->errors()['user'][0]);
        }

        $this->assertDatabaseHas('users', ['id' => $empleado->id]);
    }

    public function test_borra_usuario_sin_movimientos(): void
    {
        $empleado = User::factory()->staff()->create();

        app(UserService::class)->deleteUser($empleado);

        $this->assertDatabaseMissing('users', ['id' => $empleado->id]);
    }

    public function test_borra_a_quien_solo_deshizo_un_lote_ajeno_y_el_lote_queda_sin_autor_de_deshacer(): void
    {
        $otro = User::factory()->staff()->create();
        $lote = $this->lote($this->admin, [
            'status' => ProductImportBatch::DESHECHO,
            'undone_at' => now(),
            'undone_by' => $otro->id,
        ]);

        app(UserService::class)->deleteUser($otro);

        $this->assertDatabaseMissing('users', ['id' => $otro->id]);
        $this->assertNull($lote->fresh()->undone_by);
    }
}
