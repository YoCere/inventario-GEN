<?php

namespace App\Console\Commands;

use App\DTOs\ProductData;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Services\CategoryService;
use App\Services\ProductService;
use App\Services\Telegram\UnidadDeVenta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Carga masiva de productos desde el JSON que sale de transcribir los audios de
 * inventario de un cliente (formato: productos_nuevos[] + actualizaciones_productos_existentes[]).
 *
 * Cada producto pasa por ProductService, igual que el formulario: SKU, slug, fila de
 * stock en la ubicación por defecto, bitácora y cache de la tienda. Nunca INSERT directo.
 *
 * Por defecto SIMULA: corre todo dentro de una transacción y la deshace al final, así
 * el reporte es exactamente lo que pasaría. Con --confirmar guarda, todo o nada.
 */
class ImportarProductosJson extends Command
{
    protected $signature = 'productos:importar-json
        {archivo : Ruta al JSON}
        {--usuario= : Email del usuario que queda como autor en la bitácora}
        {--confirmar : Guardar de verdad (sin esto solo simula)}';

    protected $description = 'Importa productos nuevos y aumentos de stock desde el JSON de inventario por audios (simula por defecto)';

    private const STOCK_MINIMO_POR_DEFECTO = 1;

    /** @var list<string> */
    private array $avisos = [];

    public function handle(ProductService $productos, CategoryService $categorias, UnidadDeVenta $unidades): int
    {
        $datos = $this->leerArchivo((string) $this->argument('archivo'));
        if ($datos === null) {
            return self::FAILURE;
        }

        $usuario = User::where('email', (string) $this->option('usuario'))->first();
        if (! $usuario) {
            $this->error('Falta --usuario=<email> de un usuario existente (queda como autor en la bitácora).');

            return self::FAILURE;
        }
        auth()->setUser($usuario);

        $confirmar = (bool) $this->option('confirmar');
        $this->line($confirmar ? '<comment>MODO REAL: se guardará todo o nada.</comment>' : '<info>SIMULACIÓN: no se guarda nada.</info>');

        $creados = $saltados = $actualizados = 0;
        $categoriasAntes = DB::table('categories')->count();

        DB::beginTransaction();
        try {
            $existentes = $this->nombresExistentes();
            $vistosEnArchivo = [];

            foreach ($datos['productos_nuevos'] ?? [] as $fila) {
                $ref = 'audio #'.($fila['numero_audio'] ?? '?');
                $nombre = trim((string) ($fila['nombre'] ?? ''));
                $clave = $this->normalizar($nombre);

                if ($nombre === '') {
                    throw new \RuntimeException("{$ref}: producto sin nombre.");
                }
                // Primero el repetido dentro del mismo archivo (otro modelo con el mismo
                // nombre dictado): se diferencia por precio. Después, lo que ya estaba
                // en el sistema antes de importar: eso no se duplica.
                if (isset($vistosEnArchivo[$clave])) {
                    $nuevo = "{$nombre} - Bs ".$this->bs($fila['precio_venta'] ?? 0);
                    $this->avisos[] = "{$ref}: nombre repetido en el archivo, se crea como \"{$nuevo}\".";
                    $nombre = $nuevo;
                    $clave = $this->normalizar($nombre);
                }
                if (isset($existentes[$clave])) {
                    $this->avisos[] = "{$ref}: \"{$nombre}\" ya existe en el sistema (id {$existentes[$clave]}), no se crea.";
                    $saltados++;

                    continue;
                }

                $minimo = $fila['stock_minimo'] ?? null;
                if ($minimo === null) {
                    $this->avisos[] = "{$ref}: sin stock mínimo, se usa ".self::STOCK_MINIMO_POR_DEFECTO.'.';
                    $minimo = self::STOCK_MINIMO_POR_DEFECTO;
                }

                $producto = $productos->createProduct(new ProductData(
                    category_id: $categorias->findOrCreateByName((string) $fila['categoria'])->id,
                    unit_id: $this->unidad($unidades, $fila['unidad_medida'] ?? null, $ref)->id,
                    sku: null,
                    name: $nombre,
                    purchase_price: $this->centavos($fila['precio_compra'] ?? null, $ref, 'precio_compra'),
                    selling_price: $this->centavos($fila['precio_venta'] ?? null, $ref, 'precio_venta'),
                    quantity: $this->entero($fila['stock'] ?? null, $ref, 'stock'),
                    min_stock: (int) $minimo,
                    is_active: true,
                    description: null,
                    notes: "Importado del inventario por audios ({$ref}).",
                ));

                $vistosEnArchivo[$clave] = true;
                $existentes[$clave] = $producto->id;
                $creados++;
            }

            foreach ($datos['actualizaciones_productos_existentes'] ?? [] as $fila) {
                $nombre = trim((string) ($fila['nombre'] ?? ''));
                $id = $existentes[$this->normalizar($nombre)] ?? null;
                if (! $id) {
                    $this->avisos[] = "Aumento: \"{$nombre}\" NO existe en el sistema, no se aplica (+{$fila['incremento_stock']}). Revisar a mano.";

                    continue;
                }
                $this->aumentar($productos, Product::findOrFail($id), $fila);
                $actualizados++;
            }
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error('Error, no se guardó nada: '.$e->getMessage());

            return self::FAILURE;
        }

        $categoriasNuevas = DB::table('categories')->count() - $categoriasAntes;
        $confirmar ? DB::commit() : DB::rollBack();

        foreach ($this->avisos as $aviso) {
            $this->line("  - {$aviso}");
        }
        $this->newLine();
        $this->info(($confirmar ? 'Guardado' : 'Simulado').": {$creados} creados, {$saltados} ya existían, {$actualizados} aumentos de stock, {$categoriasNuevas} categorías nuevas.");
        if (! $confirmar) {
            $this->line('Para guardar, repetir con --confirmar.');
        }

        return self::SUCCESS;
    }

    /** @return array<string,mixed>|null */
    private function leerArchivo(string $ruta): ?array
    {
        if (! is_file($ruta)) {
            $this->error("No existe el archivo: {$ruta}");

            return null;
        }
        $datos = json_decode((string) file_get_contents($ruta), true);
        if (! is_array($datos)) {
            $this->error('El archivo no es un JSON válido.');

            return null;
        }

        return $datos;
    }

    /** @return array<string,int> nombre normalizado => id */
    private function nombresExistentes(): array
    {
        $mapa = [];
        foreach (Product::query()->pluck('name', 'id') as $id => $nombre) {
            $mapa[$this->normalizar($nombre)] = $id;
        }

        return $mapa;
    }

    /** "Cíntos  de Cuero" y "cintos de cuero" son el mismo producto. */
    private function normalizar(string $texto): string
    {
        return Str::of($texto)->ascii()->lower()->squish()->toString();
    }

    private function unidad(UnidadDeVenta $unidades, ?string $dicho, string $ref): Unit
    {
        if ($dicho === null || trim($dicho) === '') {
            $unidad = $unidades->porDefecto();
            $this->avisos[] = "{$ref}: sin unidad de medida, se usa \"".($unidad?->name ?? '?').'".';
        } else {
            $unidad = $unidades->buscar($dicho);
        }

        return $unidad ?? throw new \RuntimeException("{$ref}: no hay una unidad que corresponda a \"{$dicho}\". Crearla primero en Ajustes.");
    }

    private function centavos(mixed $bs, string $ref, string $campo): int
    {
        if (! is_numeric($bs) || $bs < 0) {
            throw new \RuntimeException("{$ref}: {$campo} inválido (".var_export($bs, true).').');
        }

        return (int) round(((float) $bs) * 100);
    }

    private function entero(mixed $valor, string $ref, string $campo): int
    {
        if (! is_numeric($valor) || (int) $valor != $valor || $valor < 0) {
            throw new \RuntimeException("{$ref}: {$campo} inválido (".var_export($valor, true).').');
        }

        return (int) $valor;
    }

    private function bs(mixed $valor): string
    {
        return rtrim(rtrim(number_format((float) $valor, 2, '.', ''), '0'), '.');
    }

    /** Mismo camino que editar el producto en el formulario: nuevo stock = actual + incremento. */
    private function aumentar(ProductService $productos, Product $producto, array $fila): void
    {
        $ref = "Aumento \"{$producto->name}\"";
        $incremento = $this->entero($fila['incremento_stock'] ?? null, $ref, 'incremento_stock');
        $compra = isset($fila['nuevo_precio_compra']) ? $this->centavos($fila['nuevo_precio_compra'], $ref, 'nuevo_precio_compra') : (int) $producto->purchase_price;
        $venta = isset($fila['nuevo_precio_venta']) ? $this->centavos($fila['nuevo_precio_venta'], $ref, 'nuevo_precio_venta') : (int) $producto->selling_price;

        $productos->updateProduct($producto, new ProductData(
            category_id: (int) $producto->category_id,
            unit_id: (int) $producto->unit_id,
            sku: $producto->sku,
            name: $producto->name,
            purchase_price: $compra,
            selling_price: $venta,
            quantity: (int) $producto->quantity + $incremento,
            min_stock: (int) $producto->min_stock,
            is_active: (bool) $producto->is_active,
            description: $producto->description,
            notes: $producto->notes,
            image_path: $producto->image_path,
            location_id: $producto->stocks()->value('location_id'),
            is_public: (bool) $producto->is_public,
            featured: (bool) $producto->featured,
            sin_code: $producto->sin_code,
        ));

        $this->avisos[] = "{$ref}: stock {$producto->quantity} → ".($producto->quantity + $incremento)
            .", compra Bs ".$this->bs($compra / 100).", venta Bs ".$this->bs($venta / 100).'.';
    }
}
