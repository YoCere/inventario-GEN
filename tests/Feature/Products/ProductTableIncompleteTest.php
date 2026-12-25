<?php

namespace Tests\Feature\Products;

use App\Livewire\Products\ProductTable;
use App\Models\Product;
use App\Shop\Models\ProductImage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProductTableIncompleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_missing_price_filters_products_with_selling_price(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $withPrice = Product::factory()->create(['selling_price' => 5000]);
        $noPrice   = Product::factory()->create(['selling_price' => 0]);

        Livewire::test(ProductTable::class)
            ->set('onlyMissingPrice', true)
            ->assertSee($noPrice->sku)
            ->assertDontSee($withPrice->sku);
    }

    public function test_only_missing_photo_filters_products_without_images(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $withPhoto = Product::factory()->create();
        ProductImage::create([
            'product_id' => $withPhoto->id, 'path' => 'p.webp',
            'path_thumb' => 't.webp', 'path_card' => 'c.webp', 'path_full' => 'f.webp',
            'sort_order' => 0, 'is_primary' => true,
        ]);
        $noPhoto = Product::factory()->create(['image_path' => null]);

        Livewire::test(ProductTable::class)
            ->set('onlyMissingPhoto', true)
            ->assertSee($noPhoto->sku)
            ->assertDontSee($withPhoto->sku);
    }

    public function test_foto_legacy_no_cuenta_como_sin_foto(): void
    {
        // Las fotos del bot y de productos viejos viven en image_path, sin galería:
        // el ojo las muestra, así que el filtro «Sin foto» no puede listarlas.
        $this->actingAs(User::factory()->admin()->create());
        $legacy = Product::factory()->create(['image_path' => 'products/vieja.jpg']);
        $vacio = Product::factory()->create(['image_path' => '']);
        $noPhoto = Product::factory()->create(['image_path' => null]);

        $this->assertTrue($legacy->hasDisplayImage());

        Livewire::test(ProductTable::class)
            ->set('onlyMissingPhoto', true)
            ->assertSee($noPhoto->sku)
            ->assertSee($vacio->sku)
            ->assertDontSee($legacy->sku);
    }
}
