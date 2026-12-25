<?php

namespace Tests\Feature\Products;

use App\Livewire\Products\ProductForm;
use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Precios del alta de producto. El campo (<x-currency-input>) convierte lo escrito a
 * centavos en el navegador (resources/js/money-input.js, probado con node --test);
 * acá se fija lo que le toca al servidor: que "5" (500 centavos) se guarde como 5 Bs
 * y que el formulario no vuelva a ir al servidor mientras se escribe.
 */
class ProductFormPriceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_precio_5_se_guarda_como_500_centavos(): void
    {
        $this->formulario()
            ->set('purchase_price', 500)
            ->set('selling_price', 1250)
            ->call('save')
            ->assertHasNoErrors();

        $producto = Product::where('name', 'Galletas')->firstOrFail();
        $this->assertSame(500, $producto->purchase_price);
        $this->assertSame(1250, $producto->selling_price);
    }

    public function test_precio_negativo_avisa_en_castellano_con_el_nombre_del_campo(): void
    {
        $this->formulario()
            ->set('purchase_price', -1)
            ->call('save')
            ->assertHasErrors(['purchase_price' => 'min'])
            ->assertSee('precio de compra');
    }

    public function test_los_precios_no_se_sincronizan_mientras_se_escribe_y_muestran_la_ayuda(): void
    {
        $this->formulario()
            ->assertSeeHtml("entangle('purchase_price')")
            ->assertDontSeeHtml("entangle('purchase_price').live")
            ->assertSeeHtml("entangle('selling_price')")
            ->assertDontSeeHtml("entangle('selling_price').live")
            ->assertSee('Para centavos usa punto o coma: 12.50');
    }

    private function formulario()
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('emprendedor');

        return Livewire::actingAs($user)
            ->test(ProductForm::class)
            ->call('create')
            ->set('name', 'Galletas')
            ->set('category_id', Category::factory()->create()->id)
            ->set('unit_id', Unit::factory()->create()->id);
    }
}
