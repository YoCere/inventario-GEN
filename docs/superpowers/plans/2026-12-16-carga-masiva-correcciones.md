# Carga masiva: correcciones de la revisión — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Corregir los 10 hallazgos de la revisión de `fcf9e28` (importador web + bot), de mayor a menor daño para el negocio.

**Architecture:** Nada se rehace. Casi todo vive en `ProductImportService`; el bot y los usuarios son archivos aparte y se pueden trabajar en paralelo. Cada tarea es un commit con su test.

**Tech Stack:** Laravel 11, Livewire 3, PHPUnit sobre sqlite `:memory:`. Producción: MySQL 8.

**Branch / worktree:** `fix/carga-masiva-revision` en `D:\PROGRAMAS\laragon\www\ims-fiscal-falmus`.

Los 10 hallazgos se verificaron leyendo el código (2026-12-16): los 10 son reales.

---

## Tablero

| Prioridad | Tarea | Hallazgo | Qué le pasa al negocio hoy | Agente |
|---|---|---|---|---|
| **P0** | T1 | #1 | Un lote con aumentos **nunca** se puede deshacer en producción | Importador |
| **P0** | T2 | #2 | "1.000" se guarda como 1 y "1.500" como Bs 1,50, sin aviso | Importador |
| **P0** | T3 | #5 | Con dos productos del mismo nombre, el aumento cae en uno al azar | Importador |
| **P1** | T4 | #8 + #7 | El bot pierde un producto completo si se tocó Editar; "cancelar todo" responde algo falso | Bot |
| **P1** | T5 | #6 | Deshacer borra productos usados en recetas, producción o traspasos | Importador |
| **P1** | T6 | #4 | El aumento de un producto creado en el mismo archivo se pierde | Importador |
| **P1** | T7 | #3 | Desmarcar un aumento repetido no destraba Confirmar | Importador |
| **P2** | T8 | #9 | Borrar a un empleado que importó muestra un error de SQL | Usuarios y pantalla |
| **P2** | T9 | #10 | La vista dice "(no existe)" de una unidad que sí se reconoció | Usuarios y pantalla |

**Criterio:** P0 = datos equivocados sin aviso, o una función prometida que no anda. P1 = se pierde trabajo o queda algo roto en un caso menos común. P2 = confunde, sin dañar datos.

## Sprints

| Sprint | Meta | Tareas | En paralelo | Salida |
|---|---|---|---|---|
| **1. Datos correctos** | Ningún número ni producto equivocado; Deshacer funciona | T1, T2, T3 (Importador) + T4 (Bot) | Importador y Bot | Revisor + tests de Import, Products y Telegram → **se puede desplegar** |
| **2. Nada se pierde** | Casos cruzados del importador | T5, T6, T7 (Importador) + T8 (Usuarios) | Importador y Usuarios | Revisor + los mismos tests |
| **3. Pulido y cierre** | Pantalla clara, suite completa, merge | T9 + suite completa + verificación en MySQL | — | Merge a `main` |

T9 espera al sprint 3 porque lee el `unit_id` que calcula el servicio, y así no pisa al Importador.

## Agentes

| Agente | Modelo | Puede tocar | No puede tocar |
|---|---|---|---|
| **Importador** | sonnet | `app/Services/Import/*`, `app/Console/Commands/ImportarProductosJson.php`, `tests/Feature/Import/*`, `tests/Feature/Products/ImportarProductosJsonTest.php` | bot, usuarios, vistas |
| **Bot** | sonnet | `app/Services/Telegram/BotHandler.php`, `app/Services/Telegram/BotProductHandler.php`, `tests/Feature/Telegram/BotDictadoSeguidoTest.php` | importador |
| **Usuarios y pantalla** | haiku | `app/Services/UserService.php`, `tests/Feature/Users/*`, `resources/views/livewire/products/product-import.blade.php`, `tests/Feature/Import/ProductImportScreenTest.php` | servicio de importación |
| **Revisor** | superpowers:code-reviewer | solo lectura | todo |

**Reglas comunes (van en el encargo de cada agente):**
- Trabajar solo en el worktree. No tocar `inventory-management-system`, `vendor/` ni `public/build`.
- Primero el test y verlo fallar por el motivo correcto; después el arreglo.
- Solo `php artisan test <rutas>`. **Nunca** `migrate`, `migrate:fresh` ni tests contra MySQL: `RefreshDatabase` borra la base a la que apunte.
- Dos agentes comparten el árbol: commitear con rutas explícitas (`git commit -m "..." -- <archivos>`), nunca `git add -A`.
- Un commit por tarea, con la línea `Co-Authored-By` del modelo que la hizo.
- Reportar: estado, rojo y verde de cada test, SHA, desvíos del plan y por qué.

---

## SPRINT 1

### T1 (P0): Deshacer un lote con aumentos en MySQL

**Files:** Modify `app/Services/Import/ProductImportService.php` (`undo()`); Test `tests/Feature/Import/ProductImportUndoTest.php`

**Causa:** MySQL reordena las claves de una columna JSON. `$ahora !== $a['despues']` compara también el orden, así que siempre da distinto. SQLite conserva el orden y por eso los tests pasan.

- [ ] **Step 1: Test que falla** (reproduce el reordenamiento de MySQL sin necesitar MySQL)

```php
    public function test_deshace_aumentos_aunque_mysql_reordene_las_claves_del_json(): void
    {
        $this->aplicar([$this->crear('Base')]);
        $lote = $this->aplicar([
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Base', 'incremento' => 5, 'precio_venta' => 120],
        ]);

        // MySQL guarda las claves de un JSON ordenadas por largo: quantity, selling_price, purchase_price.
        $efectos = $lote->effects;
        foreach (['antes', 'despues'] as $k) {
            $v = $efectos['aumentos'][0][$k];
            $efectos['aumentos'][0][$k] = [
                'quantity' => $v['quantity'],
                'selling_price' => $v['selling_price'],
                'purchase_price' => $v['purchase_price'],
            ];
        }
        $lote->update(['effects' => $efectos]);

        app(ProductImportService::class)->undo($lote->fresh(), $this->user);

        $this->assertSame(10, (int) Product::sole()->quantity);
        $this->assertSame(10000, (int) Product::sole()->selling_price);
    }
```

- [ ] **Step 2:** `php artisan test tests/Feature/Import/ProductImportUndoTest.php` → FAIL con «No se puede deshacer».
- [ ] **Step 3: Arreglo.** En `undo()`, reemplazar `if ($ahora !== $a['despues']) {` por `if ($ahora === null || ! $this->mismosValores($ahora, $a['despues'])) {` y agregar:

```php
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
```

- [ ] **Step 4:** Mismo comando → PASS.
- [ ] **Step 5:** Commit `fix(import): deshacer lotes con aumentos en MySQL`

### T2 (P0): Números con separador de miles

**Files:** Modify `app/Services/Import/ProductImportService.php`; Test `tests/Feature/Import/ProductImportNumerosTest.php` (nuevo; copiar el `setUp` de `ProductImportApplyTest`)

**Regla:** en Bolivia el punto separa miles y la coma, decimales.

| Escrito (texto) | Se lee |
|---|---|
| `1.000` | 1000, con aviso |
| `1.234,50` | 1234,50, con aviso |
| `1,234.50` | 1234,50, con aviso |
| `12,50` / `12.50` / `0.500` | 12,50 / 12,50 / 0,5 |
| `1,000` | **error**: puede ser mil o uno |
| número real de Excel o JSON (no texto) | tal cual |

- [ ] **Step 1: Tests que fallan**

```php
    /** @return array<string, array{0: mixed, 1: int}> */
    public static function precios(): array
    {
        return [
            'miles' => ['1.500', 150000],
            'miles y decimales' => ['1.234,50', 123450],
            'formato ingles' => ['1,234.50', 123450],
            'coma decimal' => ['12,50', 1250],
            'punto decimal' => ['12.50', 1250],
            'menor a uno' => ['0.500', 50],
            'numero real' => [1.5, 150],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('precios')]
    public function test_lee_el_precio_como_se_escribe_en_bolivia(mixed $escrito, int $centavos): void
    {
        $this->svc()->apply($this->filas([$this->crear('X', ['precio_compra' => 0, 'precio_venta' => $escrito])]), $this->user, 'x');

        $this->assertSame($centavos, (int) Product::sole()->selling_price);
    }

    public function test_stock_minimo_e_incremento_con_miles(): void
    {
        $this->svc()->apply($this->filas([$this->crear('X', ['stock' => '1.000', 'stock_minimo' => '1.200'])]), $this->user, 'x');
        $this->svc()->apply($this->filas([['accion' => ImportRow::AUMENTAR, 'nombre' => 'X', 'incremento' => '2.000']]), $this->user, 'y');

        $p = Product::with('stocks')->sole();
        $this->assertSame(3000, (int) $p->quantity);
        $this->assertSame(3000, (int) $p->stocks->sum('quantity'));
        $this->assertSame(1200, (int) $p->min_stock);
    }

    public function test_avisa_como_leyo_el_numero(): void
    {
        [$f] = $this->filas([$this->crear('X', ['stock' => '1.000'])]);

        $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, '«1.000» se leyó como 1000')));
    }

    public function test_mil_con_coma_es_ambiguo_y_da_error(): void
    {
        [$f] = $this->filas([$this->crear('X', ['stock' => '1,000'])]);

        $this->assertSame(ImportRow::ERROR, $f['estado']);
        $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, 'sin separador')));
    }
```

- [ ] **Step 2:** `php artisan test tests/Feature/Import/ProductImportNumerosTest.php` → FAIL.
- [ ] **Step 3: Arreglo.** Reemplazar `decimal()` y hacer que **toda** lectura de números pase por ahí:

```php
    /** Punto de miles y coma decimal, como se escribe en Bolivia. Los números reales no se tocan. */
    private function decimal(mixed $v): mixed
    {
        if (! is_string($v)) {
            return $v;
        }
        $v = trim($v);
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
        return is_string($v) && preg_match('/^[1-9]\d{0,2}(,\d{3})+$/', trim($v)) === 1;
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

    /** Error si un número es ambiguo; aviso si se interpretó un separador de miles. */
    private function revisarSeparadores(array $f, array $campos): array
    {
        foreach ($campos as $campo) {
            if ($this->esAmbiguo($f[$campo])) {
                return $this->error($f, "No queda claro si «{$f[$campo]}» es mil o uno: escribilo sin separador.");
            }
            if (is_string($f[$campo]) && preg_match('/^[1-9]\d{0,2}([.,]\d{3})+([.,]\d+)?$/', trim($f[$campo]))) {
                $f['mensajes'][] = "«{$f[$campo]}» se leyó como ".$this->decimal($f[$campo]).'.';
            }
        }

        return $f;
    }
```

Llamar a `revisarSeparadores()` al inicio de `validarNumeros()` (`precio_compra`, `precio_venta`, `stock`, `stock_minimo`) y de `analizarAumento()` después de ubicar el producto (`incremento`, `precio_compra`, `precio_venta`); si devuelve `ERROR`, retornar la fila. Reemplazar por `$this->entero(...)` los `(int)` de `$f['stock']`, `$f['stock_minimo']` y `$f['incremento']` en `validarNumeros`, `analizarAumento`, `apply` y `aplicarAumento`. Comprobar con `grep -n "(int) \$f\[" app/Services/Import/ProductImportService.php` que solo quede `unit_id`.

- [ ] **Step 4:** `php artisan test tests/Feature/Import` → PASS todo.
- [ ] **Step 5:** Commit `fix(import): leer separador de miles en vez de dividir por mil`

### T3 (P0): Aumento ambiguo cuando dos productos comparten nombre

**Files:** Modify `app/Services/Import/ProductImportService.php`; Test `tests/Feature/Import/ProductImportAumentosTest.php` (nuevo; mismo `setUp`)

**Caso real:** la talabartería ya tiene dos «Billeteras de cuero para mujer» (audios 1 y 2).

- [ ] **Step 1: Test que falla**

```php
    public function test_aumento_con_dos_productos_del_mismo_nombre_es_error(): void
    {
        $this->svc()->apply($this->filas([
            $this->crear('Billetera', ['precio_venta' => 130]),
            $this->crear('Billetera', ['precio_venta' => 160]),
        ]), $this->user, 'a');

        [$f] = $this->filas([['accion' => ImportRow::AUMENTAR, 'nombre' => 'billetera', 'incremento' => 60]]);

        $this->assertSame(ImportRow::ERROR, $f['estado']);
        foreach (Product::pluck('sku') as $sku) {
            $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, $sku)), 'Tiene que decir cuáles son.');
        }
    }
```

- [ ] **Step 2:** Correr el archivo → FAIL (estado `aumento`).
- [ ] **Step 3: Arreglo.** `nombresExistentes()` pasa a devolver `array<string, list<int>>` (`$mapa[$clave][] = (int) $id;`). Las altas usan `isset($existentes[$clave])` y `$existentes[$clave][0]`. Para los aumentos, antes de llamar a `analizarAumento()`:

```php
                $ids = $existentes[$clave] ?? [];
                if (count($ids) > 1) {
                    $skus = Product::whereIn('id', $ids)->orderBy('id')->pluck('sku')->implode(', ');
                    $filas[$i] = $this->error($f, 'Hay '.count($ids)." productos con ese nombre ({$skus}). Cambiales el nombre para distinguirlos o sumá el stock desde el producto.");

                    continue;
                }
```

- [ ] **Step 4:** `php artisan test tests/Feature/Import tests/Feature/Products` → PASS.
- [ ] **Step 5:** Commit `fix(import): no aumentar stock a ciegas si el nombre está repetido`

### T4 (P1): Bot — no perder el alta en edición y responder bien al cancelar

**Files:** Modify `app/Services/Telegram/BotProductHandler.php` (`guardarSiEstaCompleto`), `app/Services/Telegram/BotHandler.php` (`handleOutOfContextInput`); Test `tests/Feature/Telegram/BotDictadoSeguidoTest.php`

- [ ] **Step 1: Tests que fallan** (agregar también el helper `toqueDeBoton` copiándolo de `BotAltaEscritaTest`)

```php
    public function test_si_estaba_editando_un_alta_completa_tambien_se_guarda(): void
    {
        $this->altaHastaRevision('Mate imperial');
        $this->toqueDeBoton('prod:editar');

        $this->mandarTexto('crear un producto');

        $this->assertSame(['Mate imperial'], Product::pluck('name')->all());
    }

    public function test_si_estaba_corrigiendo_un_campo_se_guarda_con_lo_que_tenia(): void
    {
        $this->altaHastaRevision('Mate imperial');
        $this->toqueDeBoton('prod:editar');
        $this->toqueDeBoton('prod:campo:nombre');

        $this->mandarTexto('crear un producto');

        $this->assertSame(['Mate imperial'], Product::pluck('name')->all());
    }

    public function test_cancelar_todo_no_guarda_ni_dice_que_faltaban_datos(): void
    {
        $this->altaHastaRevision('Mate imperial');
        $this->enviados = [];

        $this->mandarTexto('cancelar todo');

        $this->assertSame(0, Product::count());
        $this->assertNull($this->paso());
        $textos = implode("\n", $this->enviados);
        $this->assertStringContainsString('Proceso anterior cancelado', $textos);
        $this->assertStringNotContainsString('faltaban datos', $textos);
        $this->assertStringNotContainsString('Empiezo el siguiente', $textos);
    }
```

- [ ] **Step 2:** Correr el archivo → los 3 FAIL.
- [ ] **Step 3: Arreglo.** En `guardarSiEstaCompleto()` cambiar `if ($conversation->step !== self::STEP_REVISAR) {` por `if (! $this->enRevision($conversation->step)) {` y actualizar su docblock. En `BotHandler`, la última rama solo nombra el producto perdido si llega otra alta:

```php
                $perdido = $pideUnAlta && str_starts_with($conv->step, 'nuevo:')
                    ? $this->productHandler->nombreEnCurso($conv)
                    : null;
```

- [ ] **Step 4:** `php artisan test tests/Feature/Telegram tests/Feature/Metrics` → PASS.
- [ ] **Step 5:** Commit `fix(bot): guardar también el alta que se estaba corrigiendo y no mentir al cancelar`

**Cierre del sprint 1:** Revisor sobre `git diff main...HEAD`; corregir lo importante antes de seguir.

---

## SPRINT 2

### T5 (P1): No deshacer productos que ya están en uso

**Files:** Modify `app/Services/Import/ProductImportService.php` (`undo()`); Test `tests/Feature/Import/ProductImportUndoTest.php`

- [ ] **Step 1: Test que falla.** Importar «Cuero» y «Cinto», crear `BillOfMaterial` de «Cinto» con un `BomComponent` de «Cuero», llamar a `undo()` y esperar `ImportException` cuyos `detalles` nombren a «Cuero» y «Cinto» con la palabra `receta`; `Product::count()` sigue en 2 y el lote en `aplicado`. Segundo test igual con un `StockTransferItem` y la palabra `traspaso`. Usar las columnas de las migraciones `2026_06_08_000001`, `2026_06_08_000002` y `2026_05_15_163141`.
- [ ] **Step 2:** Correr el archivo → FAIL (no lanza).
- [ ] **Step 3: Arreglo.** En el bucle de `creados`, entre el chequeo de ventas y el de stock: `elseif ($uso = $this->motivoEnUso($p->id)) { $bloqueos[] = "«{$p->name}» {$uso}."; }`, con:

```php
    /** Usos que no son venta ni compra. El borrado es lógico: las claves foráneas no lo frenan. */
    private function motivoEnUso(int $id): ?string
    {
        return match (true) {
            BillOfMaterial::where('product_id', $id)->exists(),
            BomComponent::where('component_product_id', $id)->exists() => 'se usa en una receta',
            ProductionOrder::where('product_id', $id)->exists(),
            ProductionConsumption::where('component_product_id', $id)->exists() => 'se usa en producción',
            StockTransferItem::where('product_id', $id)->exists() => 'tiene un traspaso de stock',
            default => null,
        };
    }
```

- [ ] **Step 4:** `php artisan test tests/Feature/Import` → PASS.
- [ ] **Step 5:** Commit `fix(import): no deshacer productos en recetas, producción o traspasos`

### T6 (P1): Aumento de un producto creado en el mismo archivo

**Files:** Modify `app/Services/Import/ProductImportService.php` (`analyze()`, `apply()`); Test `tests/Feature/Import/ProductImportAumentosTest.php`

**Trampa:** `undo()` exige que el producto creado conserve el stock importado. Si el aumento se registrara aparte, el lote no se podría deshacer. Por eso el aumento **se suma al registro del producto creado** y no va en `aumentos`.

- [ ] **Step 1: Tests que fallan**

```php
    public function test_aumento_sobre_un_producto_del_mismo_archivo_en_cualquier_orden(): void
    {
        foreach ([false, true] as $aumentoPrimero) {
            $nombre = $aumentoPrimero ? 'Cinto B' : 'Cinto A';
            $filas = [$this->crear($nombre, ['stock' => 10]), ['accion' => ImportRow::AUMENTAR, 'nombre' => $nombre, 'incremento' => 5]];

            $lote = $this->svc()->apply($this->filas($aumentoPrimero ? array_reverse($filas) : $filas), $this->user, 'x');

            $this->assertSame(15, (int) Product::where('name', $nombre)->sole()->quantity);
            $this->assertSame(1, $lote->summary['aumentos']);

            $this->svc()->undo($lote, $this->user);
            $this->assertSame(0, Product::where('name', $nombre)->count(), 'El lote se tiene que poder deshacer.');
        }
    }

    public function test_aumento_de_un_alta_desmarcada_o_repetida_es_error(): void
    {
        $aumento = ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto', 'incremento' => 5];

        $desmarcada = $this->filas([$this->crear('Cinto', ['incluir' => false]), $aumento]);
        $repetida = $this->filas([$this->crear('Cinto'), $this->crear('Cinto'), $aumento]);

        $this->assertSame(ImportRow::ERROR, $desmarcada[1]['estado']);
        $this->assertSame(ImportRow::ERROR, $repetida[2]['estado']);
    }
```

- [ ] **Step 2:** Correr el archivo → FAIL.
- [ ] **Step 3: Arreglo.**
  1. En `analyze()`, procesar primero las filas `CREAR` y después las `AUMENTAR`, conservando los índices originales. Durante la primera pasada contar en `$nuevos[$clave]` las altas con `incluir` verdadero y estado `OK` o `AVISO`.
  2. En un aumento sin producto existente: si `$nuevos[$clave] === 1`, validar números igual que hoy y dejar `estado = AUMENTO`, `product_id = null` y el mensaje «Se suma al producto nuevo de este archivo.»; si es mayor a 1, error «El archivo crea varios productos con ese nombre: poné el stock en cada uno.»; si no, el error actual.
  3. En `apply()`, crear primero y aumentar después. Guardar `$creadoPorNombre[$clave] = índice en $efectos['creados']`. Si el aumento trae `product_id` nulo, tomar el id de ahí, aplicar con `aplicarAumento()`, escribir `$efectos['creados'][$idx]['quantity'] = $resultado['despues']['quantity']` y contar el aumento en `summary.aumentos` sin agregarlo a `efectos.aumentos`.
- [ ] **Step 4:** `php artisan test tests/Feature/Import tests/Feature/Products` → PASS.
- [ ] **Step 5:** Commit `fix(import): aplicar aumentos sobre productos del mismo archivo`

### T7 (P1): Desmarcar un aumento repetido destraba la otra fila

**Files:** Modify `app/Services/Import/ProductImportService.php` (`analyze()`); Test `tests/Feature/Import/ProductImportAumentosTest.php`

- [ ] **Step 1: Test que falla**

```php
    public function test_desmarcar_un_aumento_repetido_destraba_el_otro(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cintos', ['stock' => 1])]), $this->user, 'a');
        $aumento = fn (int $n) => ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cintos', 'incremento' => $n];
        $filas = $this->filas([$aumento(5), $aumento(8)]);
        $this->assertSame(ImportRow::ERROR, $filas[1]['estado']);

        $filas[0]['incluir'] = false;
        $filas = $this->svc()->analyze($filas);

        $this->assertSame(ImportRow::AUMENTO, $filas[1]['estado']);
        $this->svc()->apply($filas, $this->user, 'b');
        $this->assertSame(9, (int) Product::sole()->quantity);
    }
```

- [ ] **Step 2:** Correr el archivo → FAIL.
- [ ] **Step 3: Arreglo.** Consultar y llenar `$aumentados` solo si `$f['incluir']`. Usar como clave `$f['product_id'] ?? "nuevo:{$clave}"`, para que también cubra los aumentos de T6.
- [ ] **Step 4:** `php artisan test tests/Feature/Import` → PASS.
- [ ] **Step 5:** Commit `fix(import): un aumento desmarcado no cuenta como repetido`

### T8 (P2): Mensaje claro al borrar un usuario que importó

**Files:** Modify `app/Services/UserService.php` (`deleteUser`); Test `tests/Feature/Users/DeleteUserWithImportsTest.php` (nuevo)

No se toca la migración: puede estar aplicada en producción, y conservar quién importó es lo correcto.

- [ ] **Step 1: Test que falla.** Con un admin autenticado, crear un usuario con un `ProductImportBatch`, llamar a `UserService::deleteUser()` y esperar `ValidationException` con un mensaje que contenga «importó productos»; el usuario sigue existiendo.
- [ ] **Step 2:** Correr → FAIL con `QueryException`.
- [ ] **Step 3: Arreglo**, antes de `$user->delete()`:

```php
        if (ProductImportBatch::where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['user' => 'No se puede eliminar: este usuario importó productos y queda como autor en el historial.']);
        }
```

- [ ] **Step 4:** Correr → PASS.
- [ ] **Step 5:** Commit `fix(usuarios): avisar claro si el usuario importó productos`

**Cierre del sprint 2:** Revisor sobre el diff del sprint.

---

## SPRINT 3

### T9 (P2): La pantalla muestra la unidad reconocida

**Files:** Modify `resources/views/livewire/products/product-import.blade.php` (selector de unidad); Test `tests/Feature/Import/ProductImportScreenTest.php`

- [ ] **Step 1: Test que falla.** Subir una fila con unidad «unidades» en un catálogo que tiene «Unidad»: `assertDontSee('(no existe)')` y `assertSee('unidades → Unidad')`. Con «toneladas»: `assertSee('toneladas (no existe)')`.
- [ ] **Step 2:** Correr → FAIL.
- [ ] **Step 3: Arreglo.** Reemplazar la opción extra del selector:

```blade
                                        @if($f['unidad'] && ! $unidades->contains('name', $f['unidad']))
                                            @php $reconocida = $unidades->firstWhere('id', $f['unit_id']); @endphp
                                            <option value="{{ $f['unidad'] }}">{{ $f['unidad'] }} {{ $reconocida ? '→ '.$reconocida->name : '(no existe)' }}</option>
                                        @endif
```

Una fila con error de precio no llega a resolver la unidad (`unit_id` nulo) y mostraría «(no existe)» por error. Para ese caso, mostrar solo el texto escrito, y «(no existe)» únicamente si algún mensaje de la fila empieza con «No hay una unidad».

- [ ] **Step 4:** `php artisan test tests/Feature/Import` → PASS.
- [ ] **Step 5:** Commit `fix(import): mostrar la unidad reconocida en la vista previa`

### Cierre

- [ ] Suite completa: `php artisan test` (unos 25 min) → 0 fallas.
- [ ] Probar en MySQL real, porque T1 se escapó justamente por probar solo en SQLite: en una base **nueva y vacía** (`inventario_prueba`, nunca `inventario`), importar el JSON de la talabartería, importar un aumento y deshacer ambos lotes. Necesita Laragon encendido.
- [ ] Merge a `main` con autorización del usuario.

## Fuera de este plan

- **Borrar a mano** un producto usado en una receta tampoco se frena (`ProductService::deleteProduct` solo mira compras y ventas). Es anterior a la carga masiva y cambia cómo funciona Productos: decidir aparte.
- Correr los tests de importación contra MySQL en cada cambio.
