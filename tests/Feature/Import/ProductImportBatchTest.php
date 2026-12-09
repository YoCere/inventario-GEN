<?php

namespace Tests\Feature\Import;

use App\Models\ProductImportBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductImportBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_guarda_resumen_y_efectos_como_arrays(): void
    {
        $u = User::factory()->create();
        $b = ProductImportBatch::create([
            'user_id' => $u->id,
            'source_name' => 'inventario.json',
            'status' => ProductImportBatch::APLICADO,
            'summary' => ['creados' => 2],
            'effects' => ['creados' => [['product_id' => 1, 'quantity' => 5]]],
        ]);

        $b = $b->fresh();
        $this->assertSame(2, $b->summary['creados']);
        $this->assertSame(1, $b->effects['creados'][0]['product_id']);
        $this->assertTrue($b->puedeDeshacerse());
        $this->assertTrue($b->user->is($u));
    }
}
