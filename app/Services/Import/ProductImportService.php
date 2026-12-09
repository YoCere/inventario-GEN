<?php

namespace App\Services\Import;

use App\Models\Product;
use App\Services\CategoryService;
use App\Services\ProductService;
use App\Services\Telegram\UnidadDeVenta;
use Illuminate\Support\Str;

/**
 * Carga masiva de productos: analizar (sin escribir) → aplicar (todo o nada)
 * → deshacer. Lo usan la pantalla web y el comando productos:importar-json.
 * Toda alta/edición pasa por ProductService, igual que el formulario.
 */
class ProductImportService
{
    public const STOCK_MINIMO_POR_DEFECTO = 1;
    public const MAX_FILAS = 1000;

    public function __construct(
        private ProductService $productos,
        private CategoryService $categorias,
        private UnidadDeVenta $unidades,
    ) {}

    /**
     * Marca cada fila con su estado y mensajes. No escribe nada.
     *
     * @param list<array<string,mixed>> $filas salidas de ImportRow::make (o ya analizadas y editadas)
     * @return list<array<string,mixed>>
     */
    public function analyze(array $filas): array
    {
        $existentes = $this->nombresExistentes();
        $vistos = [];

        foreach ($filas as $i => $f) {
            $f['mensajes'] = [];
            $f['estado'] = ImportRow::OK;
            $f['unit_id'] = null;
            $f['product_id'] = null;
            $nombre = trim((string) $f['nombre']);
            $clave = $this->normalizar($nombre);

            if ($nombre === '') {
                $filas[$i] = $this->error($f, 'Falta el nombre.');

                continue;
            }

            if ($f['accion'] === ImportRow::AUMENTAR) {
                $filas[$i] = $this->analizarAumento($f, $existentes[$clave] ?? null);

                continue;
            }

            if (isset($vistos[$clave])) {
                $f['mensajes'][] = "El nombre se repite en el archivo; se crea igual (corregilo después si es otro modelo).";
            } elseif (isset($existentes[$clave])) {
                $f['estado'] = ImportRow::EXISTE;
                $f['incluir'] = false;
                $f['product_id'] = $existentes[$clave];
                $f['mensajes'][] = 'Ya existe en el sistema; no se crea.';
                $filas[$i] = $f;

                continue;
            }
            $vistos[$clave] = true;

            $f = $this->validarNumeros($f);
            $f = $this->resolverUnidad($f);
            $f = $this->resolverCategoria($f);

            if ($f['estado'] !== ImportRow::ERROR && $f['mensajes'] !== []) {
                $f['estado'] = ImportRow::AVISO;
            }
            $filas[$i] = $f;
        }

        return array_values($filas);
    }

    /** "Cíntos  de Cuero" y "cintos de cuero" son el mismo producto. */
    public function normalizar(string $texto): string
    {
        return Str::of($texto)->ascii()->lower()->squish()->toString();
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

    private function analizarAumento(array $f, ?int $productId): array
    {
        if ($productId === null) {
            return $this->error($f, 'No existe un producto con ese nombre para aumentarle stock.');
        }
        if (! $this->esEnteroNoNegativo($f['incremento']) || (int) $f['incremento'] === 0) {
            return $this->error($f, 'El aumento de stock tiene que ser un número entero mayor a 0.');
        }
        foreach (['precio_compra', 'precio_venta'] as $campo) {
            if ($f[$campo] !== null && $f[$campo] !== '' && ! $this->esMontoValido($f[$campo])) {
                return $this->error($f, "El {$this->etiqueta($campo)} no es un número válido.");
            }
        }
        $f['product_id'] = $productId;
        $f['estado'] = ImportRow::AUMENTO;

        return $f;
    }

    private function validarNumeros(array $f): array
    {
        foreach (['precio_compra', 'precio_venta'] as $campo) {
            if (! $this->esMontoValido($f[$campo])) {
                return $this->error($f, "Falta o no es válido el {$this->etiqueta($campo)}.");
            }
        }
        if (! $this->esEnteroNoNegativo($f['stock'])) {
            return $this->error($f, 'El stock tiene que ser un número entero (0 o más).');
        }
        if ($f['stock_minimo'] === null || $f['stock_minimo'] === '') {
            $f['stock_minimo'] = self::STOCK_MINIMO_POR_DEFECTO;
            $f['mensajes'][] = 'Sin stock mínimo: se usa '.self::STOCK_MINIMO_POR_DEFECTO.'.';
        } elseif (! $this->esEnteroNoNegativo($f['stock_minimo'])) {
            return $this->error($f, 'El stock mínimo tiene que ser un número entero.');
        } else {
            $f['stock_minimo'] = (int) $f['stock_minimo'];
        }
        if ((float) $f['precio_compra'] > (float) $f['precio_venta']) {
            $f['mensajes'][] = 'El precio de compra es mayor que el de venta: revisalo.';
        }

        return $f;
    }

    private function resolverUnidad(array $f): array
    {
        if ($f['estado'] === ImportRow::ERROR) {
            return $f;
        }
        if ($f['unidad'] === null) {
            $unidad = $this->unidades->porDefecto();
            if ($unidad) {
                $f['mensajes'][] = "Sin unidad: se usa «{$unidad->name}».";
            }
        } else {
            $unidad = $this->unidades->buscar($f['unidad']);
        }

        if (! $unidad) {
            return $this->error($f, "No hay una unidad «{$f['unidad']}». Creala en Ajustes → Unidades o elegí otra.");
        }
        $f['unit_id'] = $unidad->id;

        return $f;
    }

    private function resolverCategoria(array $f): array
    {
        if ($f['estado'] === ImportRow::ERROR) {
            return $f;
        }
        if ($f['categoria'] === '') {
            return $this->error($f, 'Falta la categoría.');
        }
        if (! $this->categorias->findByName($f['categoria'])) {
            $f['mensajes'][] = "Categoría nueva: «{$f['categoria']}».";
        }

        return $f;
    }

    private function error(array $f, string $mensaje): array
    {
        $f['estado'] = ImportRow::ERROR;
        $f['mensajes'][] = $mensaje;

        return $f;
    }

    private function esMontoValido(mixed $v): bool
    {
        return is_numeric($v) && (float) $v >= 0;
    }

    private function esEnteroNoNegativo(mixed $v): bool
    {
        return is_numeric($v) && (float) $v >= 0 && floor((float) $v) == (float) $v;
    }

    private function etiqueta(string $campo): string
    {
        return $campo === 'precio_compra' ? 'precio de compra' : 'precio de venta';
    }
}
