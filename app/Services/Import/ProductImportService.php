<?php

namespace App\Services\Import;

use App\DTOs\ProductData;
use App\Models\BillOfMaterial;
use App\Models\BomComponent;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImportBatch;
use App\Models\ProductionConsumption;
use App\Models\ProductionOrder;
use App\Models\ProductStock;
use App\Models\PurchaseItem;
use App\Models\SaleItem;
use App\Models\StockTransferItem;
use App\Models\Unit;
use App\Models\User;
use App\Services\CategoryService;
use App\Services\ProductService;
use App\Services\Telegram\UnidadDeVenta;
use Illuminate\Support\Facades\DB;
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
    public const MAX_TEXTO = 255;
    public const MAX_PRECIO = 10_000_000;   // Bs
    public const MAX_CANTIDAD = 1_000_000;

    /** Búsquedas ya hechas (se vacía en cada analyze): evita miles de consultas iguales. */
    private array $memo = ['unidad' => [], 'categoria' => [], 'defecto' => false];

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
        $this->memo = ['unidad' => [], 'categoria' => [], 'defecto' => false];
        $existentes = $this->nombresExistentes();
        $variasUbicaciones = $this->productosConVariasUbicaciones();
        $vistos = [];
        $aumentados = [];
        $nuevos = [];     // clave => altas del archivo que sí se van a crear (incluidas y sin error)
        $altasEnArchivo = []; // clave => altas del archivo, valgan o no

        // Primero las altas y después los aumentos (así un aumento ve el alta aunque venga antes
        // en el archivo). Los índices no cambian: las filas salen en el orden original.
        foreach ([false, true] as $pasadaDeAumentos) {
            foreach ($filas as $i => $f) {
                if ((is_array($f) && ($f['accion'] ?? null) === ImportRow::AUMENTAR) !== $pasadaDeAumentos) {
                    continue;
                }
                // Una fila manipulada desde el navegador (claves faltantes, arrays) no debe reventar.
                $f = ImportRow::make(is_array($f) ? $f : []);
                $eraExiste = $f['era_existe'];
                $f['era_existe'] = false;
                if ($eraExiste) {
                    $f['incluir'] = true; // la renombraron: si sigue existiendo, abajo se vuelve a excluir
                }
                $nombre = trim((string) $f['nombre']);
                $clave = $this->normalizar($nombre);

                if ($nombre === '') {
                    $filas[$i] = $this->error($f, 'Falta el nombre.');

                    continue;
                }
                if (mb_strlen($nombre) > self::MAX_TEXTO) {
                    $filas[$i] = $this->error($f, 'El nombre es demasiado largo (máximo '.self::MAX_TEXTO.' caracteres).');

                    continue;
                }

                if ($f['accion'] === ImportRow::AUMENTAR) {
                    $ids = $existentes[$clave] ?? [];
                    if (count($ids) > 1) {
                        $skus = Product::whereIn('id', $ids)->orderBy('id')->pluck('sku')->implode(', ');
                        $filas[$i] = $this->error($f, 'Hay '.count($ids)." productos con ese nombre ({$skus}). Cambiales el nombre para distinguirlos o sumá el stock desde el producto.");

                        continue;
                    }
                    $enElArchivo = $ids === [] ? ($nuevos[$clave] ?? 0) : 0;
                    if ($ids === [] && $enElArchivo > 1) {
                        $filas[$i] = $this->error($f, 'El archivo crea varios productos con ese nombre: poné el stock en cada uno.');

                        continue;
                    }
                    $f = $this->analizarAumento($f, $ids[0] ?? null, $variasUbicaciones, $ids === [] && $enElArchivo === 1);
                    if ($f['estado'] === ImportRow::ERROR && $ids === [] && $enElArchivo === 0 && isset($altasEnArchivo[$clave])) {
                        $f['mensajes'][] = 'El alta de ese producto en este archivo está desmarcada o tiene errores.';
                    }
                    if ($f['estado'] === ImportRow::AUMENTO && $f['incluir']) {
                        $dueno = $f['product_id'] ?? "nuevo:{$clave}";
                        if (isset($aumentados[$dueno])) {
                            $f = $this->error($f, 'Aumento repetido del mismo producto: sumalos en una sola fila.');
                        } else {
                            $aumentados[$dueno] = true;
                        }
                    }
                    $filas[$i] = $f;

                    continue;
                }

                if (isset($vistos[$clave])) {
                    $f['mensajes'][] = "El nombre se repite en el archivo; se crea igual (corregilo después si es otro modelo).";
                } elseif (isset($existentes[$clave])) {
                    $f['estado'] = ImportRow::EXISTE;
                    $f['incluir'] = false;
                    $f['era_existe'] = true;
                    $f['product_id'] = $existentes[$clave][0];
                    $f['mensajes'][] = 'Ya existe en el sistema; no se crea.';
                    $filas[$i] = $f;

                    continue;
                }
                $vistos[$clave] = true;
                $altasEnArchivo[$clave] = ($altasEnArchivo[$clave] ?? 0) + 1;

                $f = $this->validarNumeros($f);
                $f = $this->resolverUnidad($f);
                $f = $this->resolverCategoria($f);

                if ($f['estado'] !== ImportRow::ERROR && $f['mensajes'] !== []) {
                    $f['estado'] = ImportRow::AVISO;
                }
                if ($f['incluir'] && $f['estado'] !== ImportRow::ERROR) {
                    $nuevos[$clave] = ($nuevos[$clave] ?? 0) + 1;
                }
                $filas[$i] = $f;
            }
        }

        return array_values($filas);
    }

    /** "Cíntos  de Cuero" y "cintos de cuero" son el mismo producto. */
    public function normalizar(string $texto): string
    {
        return Str::of($texto)->ascii()->lower()->squish()->toString();
    }

    /** @return array<string,list<int>> nombre normalizado => ids (puede haber varios con el mismo nombre) */
    private function nombresExistentes(): array
    {
        $mapa = [];
        foreach (Product::query()->pluck('name', 'id') as $id => $nombre) {
            $mapa[$this->normalizar($nombre)][] = (int) $id;
        }

        return $mapa;
    }

    /**
     * @param list<int>|null $ids solo mirar estos productos (null = todos)
     * @return array<int,true> ids de productos con stock en más de una ubicación
     */
    private function productosConVariasUbicaciones(?array $ids = null): array
    {
        $mapa = [];
        foreach ($ids === null ? [null] : array_chunk($ids, 500) as $grupo) {
            $q = ProductStock::query()->select('product_id')->groupBy('product_id')->havingRaw('count(*) > 1');
            if ($grupo !== null) {
                $q->whereIn('product_id', $grupo);
            }
            foreach ($q->pluck('product_id') as $id) {
                $mapa[(int) $id] = true;
            }
        }

        return $mapa;
    }

    /** $sobreAltaNueva: el producto todavía no existe, lo crea otra fila de este mismo archivo. */
    private function analizarAumento(array $f, ?int $productId, array $variasUbicaciones = [], bool $sobreAltaNueva = false): array
    {
        if ($productId === null && ! $sobreAltaNueva) {
            return $this->error($f, 'No existe un producto con ese nombre para aumentarle stock.');
        }
        if ($productId !== null && isset($variasUbicaciones[$productId])) {
            return $this->error($f, 'Tiene stock en varias ubicaciones: sumalo desde Compras o Ubicaciones.');
        }
        $f = $this->revisarSeparadores($f, ['incremento', 'precio_compra', 'precio_venta']);
        if ($f['estado'] === ImportRow::ERROR) {
            return $f;
        }
        if (! $this->esEnteroNoNegativo($f['incremento']) || $this->entero($f['incremento']) === 0) {
            return $this->error($f, 'El aumento de stock tiene que ser un número entero mayor a 0.');
        }
        if ($this->flotante($f['incremento']) > self::MAX_CANTIDAD) {
            return $this->error($f, 'El aumento de stock es demasiado grande (máximo '.number_format(self::MAX_CANTIDAD, 0, ',', '.').').');
        }
        foreach (['precio_compra', 'precio_venta'] as $campo) {
            if ($f[$campo] !== null && $f[$campo] !== '') {
                if (! $this->esMontoValido($f[$campo])) {
                    return $this->error($f, "El {$this->etiqueta($campo)} no es un número válido.");
                }
                if ($this->flotante($f[$campo]) > self::MAX_PRECIO) {
                    return $this->error($f, "El {$this->etiqueta($campo)} es demasiado grande.");
                }
            }
        }
        $f['product_id'] = $productId;
        $f['estado'] = ImportRow::AUMENTO;
        if ($sobreAltaNueva) {
            $f['mensajes'][] = 'Se suma al producto nuevo de este archivo.';
        }

        return $f;
    }

    private function validarNumeros(array $f): array
    {
        $f = $this->revisarSeparadores($f, ['precio_compra', 'precio_venta', 'stock', 'stock_minimo']);
        if ($f['estado'] === ImportRow::ERROR) {
            return $f;
        }
        foreach (['precio_compra', 'precio_venta'] as $campo) {
            if (! $this->esMontoValido($f[$campo])) {
                return $this->error($f, "Falta o no es válido el {$this->etiqueta($campo)}.");
            }
            if ($this->flotante($f[$campo]) > self::MAX_PRECIO) {
                return $this->error($f, "El {$this->etiqueta($campo)} es demasiado grande (máximo ".number_format(self::MAX_PRECIO, 0, ',', '.').' Bs).');
            }
        }
        if (! $this->esEnteroNoNegativo($f['stock'])) {
            return $this->error($f, 'El stock tiene que ser un número entero (0 o más).');
        }
        if ($this->flotante($f['stock']) > self::MAX_CANTIDAD) {
            return $this->error($f, 'El stock es demasiado grande (máximo '.number_format(self::MAX_CANTIDAD, 0, ',', '.').').');
        }
        if ($f['stock_minimo'] === null || $f['stock_minimo'] === '') {
            $f['stock_minimo'] = self::STOCK_MINIMO_POR_DEFECTO;
            $f['mensajes'][] = 'Sin stock mínimo: se usa '.self::STOCK_MINIMO_POR_DEFECTO.'.';
        } elseif (! $this->esEnteroNoNegativo($f['stock_minimo'])) {
            return $this->error($f, 'El stock mínimo tiene que ser un número entero.');
        } elseif ($this->flotante($f['stock_minimo']) > self::MAX_CANTIDAD) {
            return $this->error($f, 'El stock mínimo es demasiado grande (máximo '.number_format(self::MAX_CANTIDAD, 0, ',', '.').').');
        }
        if ($this->flotante($f['precio_compra']) > $this->flotante($f['precio_venta'])) {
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
            $unidad = $this->unidadPorDefecto();
            if ($unidad) {
                $f['mensajes'][] = "Sin unidad: se usa «{$unidad->name}».";
            }
        } else {
            $clave = $this->claveBusqueda($f['unidad']);
            if (! array_key_exists($clave, $this->memo['unidad'])) {
                $this->memo['unidad'][$clave] = $this->unidades->buscar($f['unidad']);
            }
            $unidad = $this->memo['unidad'][$clave];
        }

        if (! $unidad) {
            return $this->error($f, "No hay una unidad «{$f['unidad']}». Creala en Datos maestros → Formas de venta o elegí otra.");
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
        if (mb_strlen($f['categoria']) > self::MAX_TEXTO) {
            return $this->error($f, 'La categoría es demasiado larga (máximo '.self::MAX_TEXTO.' caracteres).');
        }
        if (! $this->categoriaExistente($f['categoria'])) {
            $f['mensajes'][] = "Categoría nueva: «{$f['categoria']}».";
        }

        return $f;
    }

    private function unidadPorDefecto(): ?Unit
    {
        if ($this->memo['defecto'] === false) {
            $this->memo['defecto'] = $this->unidades->porDefecto();
        }

        return $this->memo['defecto'];
    }

    private function categoriaExistente(string $nombre): ?Category
    {
        $clave = $this->claveBusqueda($nombre);
        if (! array_key_exists($clave, $this->memo['categoria'])) {
            $this->memo['categoria'][$clave] = $this->categorias->findByName($nombre);
        }

        return $this->memo['categoria'][$clave];
    }

    private function claveBusqueda(string $texto): string
    {
        return mb_strtolower(Str::of($texto)->squish()->toString());
    }

    private function error(array $f, string $mensaje): array
    {
        $f['estado'] = ImportRow::ERROR;
        $f['mensajes'][] = $mensaje;

        return $f;
    }

    private function esMontoValido(mixed $v): bool
    {
        $v = $this->decimal($v);

        return is_numeric($v) && (float) $v >= 0;
    }

    /**
     * Única limpieza de texto que usan decimal(), esAmbiguo() y revisarSeparadores():
     * sin espacios de borde, sin «+» inicial, sin ceros a la izquierda y con los
     * espacios de miles ("1 000", también U+00A0 y U+202F) quitados. Un espacio
     * que no separa grupos de 3 se deja: no es un número y da error.
     */
    private function limpiar(string $v): string
    {
        $v = preg_replace('/^[\s\x{00A0}\x{202F}]+|[\s\x{00A0}\x{202F}]+$/u', '', $v) ?? $v;
        $v = preg_replace('/^\+(?=[\d.,])/', '', $v);
        $v = preg_replace('/^0+(?=\d)/', '', $v);
        if (preg_match('/^\d{1,3}([ \x{00A0}\x{202F}]\d{3})+([.,]\d+)?$/u', $v)) {
            $v = preg_replace('/[ \x{00A0}\x{202F}]/u', '', $v);
        }

        return $v;
    }

    /** Punto de miles y coma decimal, como se escribe en Bolivia. Los números reales no se tocan. */
    private function decimal(mixed $v): mixed
    {
        if (! is_string($v)) {
            return $v;
        }
        $v = $this->limpiar($v);
        if (preg_match('/^[1-9]\d{0,2}(\.\d{3})+(,\d+)?$/', $v)) {        // 1.000 · 1.234,50
            return str_replace(',', '.', str_replace('.', '', $v));
        }
        if (preg_match('/^[1-9]\d{0,2}(,\d{3})+\.\d+$/', $v)) {           // 1,234.50
            return str_replace(',', '', $v);
        }
        if (str_contains($v, ',') && ! str_contains($v, '.')) {           // 12,50
            return str_replace(',', '.', $v);
        }

        return $v;
    }

    /** "1,000" puede ser mil o uno: no se adivina. */
    private function esAmbiguo(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[1-9]\d{0,2}(,\d{3})+$/', $this->limpiar($v)) === 1;
    }

    private function flotante(mixed $v): float
    {
        return (float) $this->decimal($v);
    }

    private function entero(mixed $v): int
    {
        return (int) $this->flotante($v);
    }

    private function esEnteroNoNegativo(mixed $v): bool
    {
        $v = $this->decimal($v);

        return is_numeric($v) && (float) $v >= 0 && floor((float) $v) == (float) $v;
    }

    private function usaSeparadorDeMiles(string $v): bool
    {
        return preg_match('/^[1-9]\d{0,2}([.,]\d{3})+([.,]\d+)?$/', $this->limpiar($v)) === 1
            || preg_match('/^[\s\x{00A0}\x{202F}]*\+?\d{1,3}([ \x{00A0}\x{202F}]\d{3})+([.,]\d+)?[\s\x{00A0}\x{202F}]*$/u', $v) === 1;
    }

    /** Error si un número es ambiguo; aviso si se interpretó un separador de miles. No cambia el valor de la fila. */
    private function revisarSeparadores(array $f, array $campos): array
    {
        foreach ($campos as $campo) {
            if ($this->esAmbiguo($f[$campo])) {
                return $this->error($f, "No queda claro si «{$f[$campo]}» es mil o uno: escribilo sin separador.");
            }
            if (is_string($f[$campo]) && $this->usaSeparadorDeMiles($f[$campo])) {
                $f['mensajes'][] = "«{$f[$campo]}» se leyó como ".str_replace('.', ',', (string) $this->decimal($f[$campo])).'.';
            }
        }

        return $f;
    }

    private function etiqueta(string $campo): string
    {
        return $campo === 'precio_compra' ? 'precio de compra' : 'precio de venta';
    }

    /**
     * Aplica las filas incluidas. Todo o nada: vuelve a analizar DENTRO de la
     * transacción (lo que mostró la vista previa puede haber cambiado) y, si
     * alguna fila incluida da error, no guarda nada.
     *
     * @param list<array<string,mixed>> $filas
     */
    public function apply(array $filas, User $user, string $origen, ?string $intento = null): ProductImportBatch
    {
        if (count($filas) > self::MAX_FILAS) {
            throw new ImportException('El archivo tiene más de '.self::MAX_FILAS.' filas. Partilo en varios.');
        }

        // Lo que la persona pidió importar, antes de revalidar: si algo ya existe cuando
        // se confirma, se omite (no es error); si no pidió nada, no hay qué hacer.
        $pedidas = array_filter($filas, fn ($f) => ($f['incluir'] ?? false) || ($f['estado'] ?? null) === ImportRow::EXISTE);
        if ($pedidas === []) {
            throw new ImportException('No hay filas para importar.');
        }

        // Aumentos que llegan sobre un alta del mismo archivo (todavía sin producto): si al
        // revalidar ya tienen producto, alguien creó ese nombre en el medio (o ya se confirmó).
        $sobreAltas = [];
        foreach (array_values($filas) as $i => $f) {
            if (($f['incluir'] ?? false) && ($f['estado'] ?? null) === ImportRow::AUMENTO && ($f['product_id'] ?? null) === null) {
                $sobreAltas[$i] = (string) ($f['nombre'] ?? '');
            }
        }

        return DB::transaction(function () use ($filas, $user, $origen, $intento, $sobreAltas) {
            if ($intento !== null && $intento !== '') {
                $previo = ProductImportBatch::where('summary->intento', $intento)->first();
                if ($previo) {
                    throw new ImportYaGuardada($previo);
                }
            }
            $filas = $this->analyze($filas);
            foreach ($sobreAltas as $i => $nombre) {
                if (($filas[$i]['product_id'] ?? null) !== null) {
                    throw new ImportException("\"{$nombre}\" se creó mientras revisabas (¿ya confirmaste este archivo?). Volvé a revisar el archivo.");
                }
            }
            $incluidas = array_values(array_filter($filas, fn ($f) => $f['incluir'] && $f['estado'] !== ImportRow::EXISTE));

            if ($incluidas === []) {
                throw new ImportException('No hay nada nuevo para importar: todo ya existe o está desmarcado.');
            }

            $errores = array_values(array_filter($incluidas, fn ($f) => $f['estado'] === ImportRow::ERROR));
            if ($errores !== []) {
                throw new ImportException(
                    'Hay filas con errores. Corregilas o desmarcalas.',
                    array_map(fn ($f) => trim(($f['ref'] ?: $f['nombre']).': '.implode(' ', $f['mensajes'])), $errores)
                );
            }
            $efectos = ['creados' => [], 'aumentos' => [], 'categorias' => []];

            $creadoPorNombre = [];
            $aumentosEnAltas = 0;
            // Primero se crea y después se aumenta: un aumento puede ser sobre un alta de este archivo.
            foreach ($incluidas as $f) {
                if ($f['accion'] === ImportRow::AUMENTAR) {
                    continue;
                }
                $categoria = $this->categoriaExistente($f['categoria']);
                if ($categoria === null) {
                    $categoria = $this->categorias->findOrCreateByName($f['categoria']);
                    $this->memo['categoria'][$this->claveBusqueda($f['categoria'])] = $categoria;
                    $efectos['categorias'][] = $categoria->id;
                }

                $producto = $this->productos->createProduct(new ProductData(
                    category_id: $categoria->id,
                    unit_id: (int) $f['unit_id'],
                    sku: null,
                    name: $f['nombre'],
                    purchase_price: $this->centavos($f['precio_compra']),
                    selling_price: $this->centavos($f['precio_venta']),
                    quantity: $this->entero($f['stock']),
                    min_stock: $this->entero($f['stock_minimo']),
                    is_active: true,
                    description: null,
                    notes: 'Importado'.($f['ref'] !== '' ? " ({$f['ref']})" : '').'.',
                ));
                $efectos['creados'][] = ['product_id' => $producto->id, 'quantity' => $this->entero($f['stock'])];
                $creadoPorNombre[$this->normalizar($f['nombre'])] = array_key_last($efectos['creados']);
            }
            foreach ($incluidas as $f) {
                if ($f['accion'] !== ImportRow::AUMENTAR) {
                    continue;
                }
                if ($f['product_id'] !== null) {
                    $efectos['aumentos'][] = $this->aplicarAumento($f);

                    continue;
                }
                // Aumento sobre un producto creado arriba: se suma a su registro (no a «aumentos»)
                // para que Deshacer siga viendo el mismo stock que dejó la importación.
                $idx = $creadoPorNombre[$this->normalizar($f['nombre'])] ?? null;
                if ($idx === null) {
                    throw new ImportException('Hay filas con errores. Corregilas o desmarcalas.', ["«{$f['nombre']}»: no se encontró el producto nuevo al que sumarle stock."]);
                }
                $resultado = $this->aplicarAumento($f, $efectos['creados'][$idx]['product_id']);
                $efectos['creados'][$idx]['quantity'] = $resultado['despues']['quantity'];
                $aumentosEnAltas++;
            }

            return ProductImportBatch::create([
                'user_id' => $user->id,
                'source_name' => $origen,
                'status' => ProductImportBatch::APLICADO,
                'summary' => array_filter([
                    'intento' => $intento ?: null,
                    'creados' => count($efectos['creados']),
                    'aumentos' => count($efectos['aumentos']) + $aumentosEnAltas,
                    'categorias_nuevas' => count($efectos['categorias']),
                    'omitidos' => count($filas) - count($incluidas),
                ], fn ($v) => $v !== null),
                'effects' => $efectos,
            ]);
        });
    }

    /** Mismo camino que editar el producto en el formulario: stock actual + incremento. */
    private function aplicarAumento(array $f, ?int $productId = null): array
    {
        // lockForUpdate: bajo REPEATABLE READ evita sumar sobre una foto vieja y pisar ventas concurrentes.
        $p = Product::lockForUpdate()->with('stocks')->findOrFail($productId ?? $f['product_id']);
        $antes = ['quantity' => (int) $p->quantity, 'purchase_price' => (int) $p->purchase_price, 'selling_price' => (int) $p->selling_price];
        $despues = [
            'quantity' => $antes['quantity'] + $this->entero($f['incremento']),
            'purchase_price' => $this->tiene($f['precio_compra']) ? $this->centavos($f['precio_compra']) : $antes['purchase_price'],
            'selling_price' => $this->tiene($f['precio_venta']) ? $this->centavos($f['precio_venta']) : $antes['selling_price'],
        ];
        $this->guardarValores($p, $despues);

        return ['product_id' => $p->id, 'antes' => $antes, 'despues' => $despues];
    }

    /** Cambia stock y precios conservando el resto del producto. */
    private function guardarValores(Product $p, array $valores): void
    {
        $this->productos->updateProduct($p, new ProductData(
            category_id: (int) $p->category_id,
            unit_id: (int) $p->unit_id,
            sku: $p->sku,
            name: $p->name,
            purchase_price: $valores['purchase_price'],
            selling_price: $valores['selling_price'],
            quantity: $valores['quantity'],
            min_stock: (int) $p->min_stock,
            is_active: (bool) $p->is_active,
            description: $p->description,
            notes: $p->notes,
            image_path: $p->image_path,
            location_id: $p->stocks()->value('location_id'),
            is_public: (bool) $p->is_public,
            featured: (bool) $p->featured,
            sin_code: $p->sin_code,
        ));
    }

    private function tiene(mixed $v): bool
    {
        return $v !== null && $v !== '';
    }

    private function centavos(mixed $bs): int
    {
        return (int) round($this->flotante($bs) * 100);
    }

    /**
     * Usos que no son venta ni compra, con una consulta por tabla para todo el lote.
     * El borrado de productos es lógico: las claves foráneas no lo frenan. Una receta
     * borrada (o cuyo producto dueño está borrado), un traspaso cancelado y sus
     * componentes no cuentan. Cada motivo dice qué hacer.
     *
     * @param list<int> $ids
     * @return array<int,string> product_id => motivo (sin punto final)
     */
    private function usosFueraDeVentas(array $ids): array
    {
        $sinRetorno = 'este lote ya no se puede deshacer; borrá a mano los productos que no uses';
        $motivos = [];
        foreach (array_chunk($ids, 500) as $grupo) {
            $consultas = [
                'se usa en una receta: sacalo de la receta y volvé a intentar' => BillOfMaterial::whereIn('product_id', $grupo)->pluck('product_id')
                    ->merge(BomComponent::whereIn('component_product_id', $grupo)->whereHas('bom.product')->pluck('component_product_id')),
                'está en un traspaso en borrador: cancelalo y volvé a intentar' => StockTransferItem::whereIn('product_id', $grupo)
                    ->whereHas('transfer', fn ($q) => $q->where('status', 'draft'))->pluck('product_id'),
                "tiene un traspaso hecho: {$sinRetorno}" => StockTransferItem::whereIn('product_id', $grupo)
                    ->whereHas('transfer', fn ($q) => $q->whereNotIn('status', ['draft', 'cancelled']))->pluck('product_id'),
                "se usa en producción: {$sinRetorno}" => ProductionOrder::whereIn('product_id', $grupo)->pluck('product_id')
                    ->merge(ProductionConsumption::whereIn('component_product_id', $grupo)->pluck('component_product_id')),
            ];
            // El último gana: los que no tienen vuelta atrás van al final, para que el mensaje los diga.
            foreach ($consultas as $motivo => $productIds) {
                foreach ($productIds as $id) {
                    $motivos[(int) $id] = $motivo;
                }
            }
        }

        return $motivos;
    }

    /** Compara valor por valor: MySQL no conserva el orden de las claves de un JSON. */
    private function mismosValores(array $a, array $b): bool
    {
        foreach (['quantity', 'purchase_price', 'selling_price'] as $campo) {
            if ((int) ($a[$campo] ?? 0) !== (int) ($b[$campo] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Deshace un lote, todo o nada. Solo si nada cambió desde que se importó:
     * productos sin compras/ventas y con el mismo stock; aumentos con el mismo
     * stock y precios. Devuelve avisos (p. ej. categorías que no se borraron).
     *
     * @return list<string>
     */
    public function undo(ProductImportBatch $batch, User $user): array
    {
        if (! $batch->puedeDeshacerse()) {
            throw new ImportException('Este lote ya fue deshecho.');
        }

        return DB::transaction(function () use ($batch, $user) {
            $batch = ProductImportBatch::lockForUpdate()->findOrFail($batch->id);
            if (! $batch->puedeDeshacerse()) {
                throw new ImportException('Este lote ya fue deshecho.');
            }
            $efectos = $batch->effects;
            $bloqueos = [];

            $idsCreados = array_map('intval', array_column($efectos['creados'] ?? [], 'product_id'));
            $idsAumentados = array_map('intval', array_column($efectos['aumentos'] ?? [], 'product_id'));
            $todos = array_values(array_unique(array_merge($idsCreados, $idsAumentados)));
            sort($todos);

            // Primero se bloquean todos los productos del lote (en orden, de a bloques) y recién
            // después se leen los usos: así, con REPEATABLE READ, no se ve una foto vieja.
            /** @var array<int,Product> $productos */
            $productos = [];
            foreach (array_chunk($todos, 500) as $grupo) {
                foreach (Product::whereIn('id', $grupo)->orderBy('id')->lockForUpdate()->with('stocks')->get() as $p) {
                    $productos[$p->id] = $p;
                }
            }

            $conVentas = [];
            foreach (array_chunk($idsCreados, 500) as $grupo) {
                foreach ([SaleItem::class, PurchaseItem::class] as $modelo) {
                    foreach ($modelo::whereIn('product_id', $grupo)->distinct()->pluck('product_id') as $id) {
                        $conVentas[(int) $id] = true;
                    }
                }
            }
            $enUso = $this->usosFueraDeVentas($idsCreados);
            $variasUbicaciones = $idsAumentados === [] ? [] : $this->productosConVariasUbicaciones($idsAumentados);

            foreach ($efectos['creados'] ?? [] as $c) {
                $p = $productos[(int) $c['product_id']] ?? null;
                if (! $p) {
                    continue; // ya lo borraron a mano
                }
                if (isset($conVentas[$p->id])) {
                    $bloqueos[] = "«{$p->name}» ya tiene ventas o compras.";
                } elseif (isset($enUso[$p->id])) {
                    $bloqueos[] = "«{$p->name}» {$enUso[$p->id]}.";
                } elseif ((int) $p->quantity !== (int) $c['quantity']) {
                    $bloqueos[] = "«{$p->name}» cambió de stock ({$c['quantity']} → {$p->quantity}).";
                }
            }
            foreach ($efectos['aumentos'] ?? [] as $a) {
                $p = $productos[(int) $a['product_id']] ?? null;
                $ahora = $p ? ['quantity' => (int) $p->quantity, 'purchase_price' => (int) $p->purchase_price, 'selling_price' => (int) $p->selling_price] : null;
                if ($ahora === null || ! $this->mismosValores($ahora, $a['despues'])) {
                    $bloqueos[] = '«'.($p->name ?? "#{$a['product_id']}").'» cambió después del aumento.';
                } elseif (isset($variasUbicaciones[$p->id])) {
                    $bloqueos[] = "«{$p->name}» hoy tiene stock en varias ubicaciones: juntalo en una sola desde Ubicaciones y volvé a intentar.";
                }
            }
            if ($bloqueos !== []) {
                throw new ImportException('No se puede deshacer: hubo movimientos después de importar.', $bloqueos);
            }

            foreach ($efectos['creados'] ?? [] as $c) {
                if ($p = $productos[(int) $c['product_id']] ?? null) {
                    $this->productos->deleteProduct($p);
                }
            }
            foreach ($efectos['aumentos'] ?? [] as $a) {
                $this->guardarValores($productos[(int) $a['product_id']], $a['antes']);
            }

            $avisos = [];
            foreach ($efectos['categorias'] ?? [] as $id) {
                $cat = Category::find($id);
                if (! $cat) {
                    continue;
                }
                if ($cat->products()->exists()) {
                    $avisos[] = "La categoría «{$cat->name}» quedó: tiene otros productos.";
                } else {
                    // products.category_id es NOT NULL con FK restrict y los productos
                    // borrados (soft delete) siguen apuntando a la categoría: no se puede borrar.
                    $avisos[] = "La categoría «{$cat->name}» quedó vacía; podés borrarla desde Categorías.";
                }
            }

            $batch->update(['status' => ProductImportBatch::DESHECHO, 'undone_at' => now(), 'undone_by' => $user->id]);

            return $avisos;
        });
    }
}
