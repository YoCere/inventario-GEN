# Carga masiva de productos (Fase 0 + Fase 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que la dueña (o quien la ayuda) cargue decenas o cientos de productos sin desarrollador ni SSH: (0) dictar al bot audio tras audio sin perder productos, y (1) subir un JSON/Excel/CSV desde la web, revisar una vista previa con errores marcados, confirmar todo-o-nada y poder deshacer el lote.

**Architecture:** La lógica del comando `productos:importar-json` se extrae a `ProductImportService` (analizar → aplicar → deshacer), que trabaja con filas en arrays simples (`ImportRow` describe la forma). Lectores separados convierten JSON de audios y XLSX/CSV a esas filas. Cada aplicación queda registrada como un `ProductImportBatch` con sus efectos, que permite deshacer mientras los productos no tengan movimientos. La pantalla web es un componente Livewire que reutiliza el patrón de `ReceiptImport`. Todo es síncrono (prod no corre `queue:work`).

**Tech Stack:** Laravel 11, Livewire 3, OpenSpout 4.32 (ya instalado vía PowerGrid), PHPUnit sobre sqlite `:memory:`.

**Contexto previo:** ver `app/Console/Commands/ImportarProductosJson.php` (lógica que se extrae, ya probada con 89 productos reales) y su test `tests/Feature/Products/ImportarProductosJsonTest.php` (debe seguir verde: el comando pasa a ser un envoltorio).

**Reglas de negocio (fuente de verdad, idénticas al comando actual):**
- Precios en Bs en la entrada → centavos enteros en la base.
- Nombre igual (sin tildes/mayúsculas/espacios dobles) a un producto **que ya existía antes de importar** → no se crea (`existe`, no incluida).
- Nombre repetido **dentro del mismo archivo** → se crea igual, con aviso.
- Sin stock mínimo → 1, con aviso. Sin unidad → unidad por defecto (`UnidadDeVenta::porDefecto`), con aviso. Unidad dicha que no existe → error (bloquea).
- Categoría: se reutiliza la existente (comparación sin tildes/mayúsculas, `CategoryService::findByName`); si no existe se creará, con aviso "categoría nueva".
- Aumento sobre producto inexistente → error (bloquea esa fila; se puede excluir).
- Aplicar es todo-o-nada y **revalida dentro de la transacción** (no se confía en lo que mostró la vista previa).

**Deploy:** `php artisan migrate` (aditiva). NUNCA `migrate:fresh`.

---

## File Structure

| Archivo | Responsabilidad |
|---|---|
| `app/Services/Telegram/BotProductHandler.php` (mod) | `guardarSiEstaCompleto()`: guarda el alta en revisión si no le falta nada |
| `app/Services/Telegram/BotHandler.php` (mod) | Al llegar un alta nueva durante la revisión, guarda la anterior en vez de descartarla |
| `database/migrations/2026_12_08_100000_create_product_import_batches_table.php` | Lotes de importación |
| `app/Models/ProductImportBatch.php` | Modelo del lote |
| `app/Services/Import/ImportRow.php` | Forma de una fila + constantes de estado |
| `app/Services/Import/ProductImportService.php` | `analyze()`, `apply()`, `undo()` |
| `app/Services/Import/ImportException.php` | Error de aplicación con lista de filas |
| `app/Services/Import/Readers/InventoryJsonReader.php` | JSON de audios → filas |
| `app/Services/Import/Readers/SpreadsheetReader.php` | XLSX/CSV → filas |
| `app/Services/Import/ImportTemplate.php` | Genera la plantilla XLSX |
| `app/Console/Commands/ImportarProductosJson.php` (mod) | Envoltorio delgado del servicio |
| `app/Http/Controllers/ProductImportTemplateController.php` | Descarga de la plantilla |
| `app/Livewire/Products/ProductImport.php` + vista | Pantalla subir → revisar → confirmar → deshacer |
| `resources/views/products/import.blade.php` | Página que monta el componente |
| `routes/web.php` (mod), `resources/views/products/index.blade.php` (mod) | Ruta y botón "Importar productos" |

---

## FASE 0 — El bot no pierde productos al dictar seguido

**Causa raíz (verificada):** con un producto en revisión (`nuevo:revisar`), un audio nuevo "Agrega un nuevo producto…" es detectado como intención de alta (`IntentDetector`, verbo "agrega"). `BotHandler::handleOutOfContextInput()` (~línea 1509) entonces hace `$conv->delete()` + "🔄 Proceso anterior cancelado." y arranca el nuevo alta: **el producto que estaba listo para guardar se pierde**. Dictando 10 audios seguidos, solo sobrevive el último (y solo si toca Guardar).

**Arreglo:** si el paso es `nuevo:revisar` y no falta ningún dato, se guarda antes de empezar el siguiente y se avisa "✅ Guardé «X». Sigo con el siguiente." En otros pasos `nuevo:*` (datos incompletos) se sigue cancelando, pero el aviso nombra qué se perdió.

### Task 1: Guardar el alta en revisión al empezar otra

**Files:**
- Modify: `app/Services/Telegram/BotProductHandler.php` (agregar método público junto a `handleButton`, ~línea 1416)
- Modify: `app/Services/Telegram/BotHandler.php` (`handleOutOfContextInput`, ~línea 1509)
- Test: `tests/Feature/Telegram/BotDictadoSeguidoTest.php`

- [ ] **Step 1: Test que falla**

```php
<?php

namespace Tests\Feature\Telegram;

use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\Setting;
use App\Models\TelegramConversation;
use App\Models\TelegramUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Messaging\TelegramService;
use App\Services\Telegram\BotHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Dictar audio tras audio. Antes, empezar un alta nueva con un producto en
 * revisión lo descartaba en silencio ("Proceso anterior cancelado"): de diez
 * audios seguidos sobrevivía el último. La dueña lo vivió como "no me sale".
 */
class BotDictadoSeguidoTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = '556';

    /** @var array<int, string> */
    private array $enviados = [];

    protected function setUp(): void
    {
        parent::setUp();

        $telegram = Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('sendMessage')->andReturnUsing(function (string $chatId, string $text) {
            $this->enviados[] = $text;

            return [];
        });
        $telegram->shouldReceive('sendChatAction')->andReturn([]);
        $telegram->shouldReceive('answerCallbackQuery')->andReturn([]);
        $telegram->shouldReceive('editMessageReplyMarkup')->andReturn([]);
        $this->app->instance(TelegramService::class, $telegram);

        Setting::set('ai_chatbot_enabled', '0');

        Unit::factory()->create(['name' => 'Unidad', 'symbol' => 'u']);
        Category::factory()->create(['name' => 'Mates', 'slug' => 'mates']);
        $almacen = Warehouse::create(['name' => 'Almacén', 'is_default' => true]);
        Location::create(['name' => 'Estante', 'warehouse_id' => $almacen->id, 'is_default' => true]);

        $duenia = User::factory()->create();
        TelegramUser::create([
            'chat_id' => self::CHAT, 'user_id' => $duenia->id,
            'identifier' => $duenia->email, 'last_login' => now(),
        ]);
    }

    public function test_empezar_otro_alta_guarda_el_que_estaba_en_revision(): void
    {
        $this->altaHastaRevision('Mate imperial');

        $this->mandarTexto('crear un producto');

        $this->assertSame(1, Product::count(), 'El producto en revisión no se puede perder.');
        $this->assertSame('Mate imperial', Product::first()->name);
        $this->assertTrue(
            collect($this->enviados)->contains(fn ($t) => str_contains($t, 'Guardé') && str_contains($t, 'Mate imperial')),
            'Tiene que avisar qué guardó.'
        );
        $this->assertStringStartsWith('nuevo:', (string) $this->paso(), 'Y seguir con el alta nuevo.');
    }

    public function test_dos_altas_seguidas_terminan_en_dos_productos(): void
    {
        $this->altaHastaRevision('Mate imperial');
        $this->mandarTexto('crear un producto');
        $this->completarAlta('Bombilla de alpaca');
        $this->mandarTexto('guardar');

        $this->assertSame(['Bombilla de alpaca', 'Mate imperial'], Product::orderBy('name')->pluck('name')->all());
    }

    public function test_alta_incompleta_se_cancela_pero_avisa_que_se_perdio(): void
    {
        $this->mandarTexto('crear un producto');
        $this->mandarTexto('Termo grande');   // solo el nombre, faltan los demás datos

        $this->mandarTexto('crear un producto');

        $this->assertSame(0, Product::count());
        $this->assertTrue(
            collect($this->enviados)->contains(fn ($t) => str_contains($t, 'Termo grande') && str_contains($t, 'no se guardó')),
            'Tiene que decir qué se perdió.'
        );
    }

    private function altaHastaRevision(string $nombre): void
    {
        $this->mandarTexto('crear un producto');
        $this->completarAlta($nombre);
        $this->assertSame('nuevo:revisar', $this->paso());
    }

    /** Mismas respuestas que BotAltaEscritaTest::altaEscritaCompleta. */
    private function completarAlta(string $nombre): void
    {
        $this->mandarTexto($nombre);
        $this->mandarTexto('mates');
        $this->mandarTexto('250');
        $this->mandarTexto('350');
        $this->mandarTexto('20');
        $this->mandarTexto('5');
        $this->mandarTexto('omitir');
    }

    private function mandarTexto(string $texto): void
    {
        app(BotHandler::class)->dispatch([
            'message' => ['from' => ['id' => (int) self::CHAT], 'text' => $texto],
        ]);
    }

    private function paso(): ?string
    {
        return TelegramConversation::where('chat_id', self::CHAT)->first()?->step;
    }
}
```

> Si `completarAlta` no llega a `nuevo:revisar` con estas respuestas, copiar la secuencia exacta de `tests/Feature/Telegram/BotAltaEscritaTest.php::altaEscritaCompleta()` (es la fuente de verdad del paso a paso) y ajustar solo los textos, no las aserciones.

- [ ] **Step 2: Correr y ver fallar**

Run: `php artisan test tests/Feature/Telegram/BotDictadoSeguidoTest.php`
Expected: FAIL en los 3 tests (0 productos / no aparece "Guardé" / no aparece "no se guardó").

- [ ] **Step 3: Método en BotProductHandler**

Agregar en `app/Services/Telegram/BotProductHandler.php`, justo antes de `public function handleButton(`:

```php
    /**
     * Guarda el alta que está esperando "Guardar" si no le falta ningún dato.
     *
     * Lo usa el ruteo cuando llega otro alta mientras esta está en revisión:
     * quien dicta audio tras audio no toca Guardar entre uno y otro, y antes el
     * producto anterior se descartaba en silencio.
     *
     * @return string|null el nombre guardado, o null si no había nada listo
     */
    public function guardarSiEstaCompleto(string $chatId, TelegramConversation $conversation): ?string
    {
        if ($conversation->step !== self::STEP_REVISAR) {
            return null;
        }

        $data = $conversation->data ?? [];
        if ($this->datosFaltantes($data) !== []) {
            return null;
        }

        $antes = Product::count();
        $this->crearProducto($chatId, $conversation, $data);

        return Product::count() > $antes ? (string) ($data['nombre'] ?? 'el producto') : null;
    }

    /** Nombre del alta en curso, para avisar qué se pierde al cancelarla. */
    public function nombreEnCurso(TelegramConversation $conversation): ?string
    {
        $nombre = trim((string) (($conversation->data ?? [])['nombre'] ?? ''));

        return $nombre !== '' ? $nombre : null;
    }
```

Verificar que `Product` esté importado arriba del archivo (`use App\Models\Product;`); si no, agregarlo. Verificar el nombre de la clave del nombre en `$data` (buscar `'nombre'` en `crearProducto`, ~línea 1060); si es otra, usar esa en ambos métodos.

- [ ] **Step 4: Usarlo en BotHandler**

En `app/Services/Telegram/BotHandler.php`, dentro de `handleOutOfContextInput()`, reemplazar el bloque:

```php
        if ($pideUnAlta || $quiereSalir) {
            $conv->delete();
            $this->telegram->sendMessage($chatId, "🔄 Proceso anterior cancelado.");
```

por:

```php
        if ($pideUnAlta || $quiereSalir) {
            // Dictado seguido: si el alta anterior ya estaba lista, se guarda en
            // vez de tirarla. Solo cuando lo que llega es OTRA alta: "cancelar
            // todo" sigue cancelando.
            $guardado = $pideUnAlta
                ? $this->productHandler->guardarSiEstaCompleto($chatId, $conv)
                : null;

            if ($guardado !== null) {
                $this->telegram->sendMessage($chatId, "✅ Guardé «{$guardado}». Sigo con el siguiente.");
            } else {
                $perdido = str_starts_with($conv->step, 'nuevo:') ? $this->productHandler->nombreEnCurso($conv) : null;
                $conv->delete();
                $this->telegram->sendMessage(
                    $chatId,
                    $perdido !== null
                        ? "⚠️ «{$perdido}» no se guardó: le faltaban datos. Empiezo el siguiente."
                        : "🔄 Proceso anterior cancelado."
                );
            }

            TelegramConversation::where('chat_id', $chatId)->delete();
```

Notas: `crearProducto` ya borra la conversación y manda su propio mensaje de éxito; el `TelegramConversation::where(...)->delete()` final garantiza que el alta nuevo arranque limpio en ambos caminos. Verificar que `TelegramConversation` esté importado en `BotHandler.php`.

- [ ] **Step 5: Correr y ver pasar + no romper el bot**

Run: `php artisan test tests/Feature/Telegram tests/Feature/Metrics`
Expected: PASS todo (incluidos los 3 nuevos). Si `TiempoDelAltaDeProductoTest` cuenta mensajes o tiempos y cambia, revisar que el cambio sea solo el mensaje nuevo, no el cálculo.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Telegram/BotProductHandler.php app/Services/Telegram/BotHandler.php tests/Feature/Telegram/BotDictadoSeguidoTest.php
git commit -m "fix(bot): dictar un alta tras otra guarda la anterior en vez de descartarla"
```

---

## FASE 1 — Importar productos desde la web

### Task 2: Tabla y modelo de lotes

**Files:**
- Create: `database/migrations/2026_12_08_100000_create_product_import_batches_table.php`
- Create: `app/Models/ProductImportBatch.php`
- Test: `tests/Feature/Import/ProductImportBatchTest.php`

- [ ] **Step 1: Test que falla**

```php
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
```

- [ ] **Step 2: Correr y ver fallar**

Run: `php artisan test tests/Feature/Import/ProductImportBatchTest.php`
Expected: FAIL (`Class "App\Models\ProductImportBatch" not found`).

- [ ] **Step 3: Migración**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_import_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('source_name');                 // nombre del archivo subido
            $t->string('status', 20)->index();         // aplicado | deshecho
            $t->json('summary');                       // contadores para mostrar
            $t->json('effects');                       // lo necesario para deshacer
            $t->timestamp('undone_at')->nullable();
            $t->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_import_batches');
    }
};
```

- [ ] **Step 4: Modelo**

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una importación aplicada. `effects` guarda lo justo para deshacerla:
 * creados[{product_id, quantity}], aumentos[{product_id, antes{}, despues{}}],
 * categorias[ids creadas por este lote].
 */
class ProductImportBatch extends Model
{
    public const APLICADO = 'aplicado';
    public const DESHECHO = 'deshecho';

    protected $fillable = ['user_id', 'source_name', 'status', 'summary', 'effects', 'undone_at', 'undone_by'];

    protected $casts = [
        'summary' => 'array',
        'effects' => 'array',
        'undone_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function puedeDeshacerse(): bool
    {
        return $this->status === self::APLICADO;
    }
}
```

- [ ] **Step 5: Correr y ver pasar**

Run: `php artisan test tests/Feature/Import/ProductImportBatchTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_12_08_100000_create_product_import_batches_table.php app/Models/ProductImportBatch.php tests/Feature/Import/ProductImportBatchTest.php
git commit -m "feat(import): lotes de importación de productos"
```

### Task 3: `ImportRow` + `ProductImportService::analyze()`

**Files:**
- Create: `app/Services/Import/ImportRow.php`
- Create: `app/Services/Import/ProductImportService.php`
- Test: `tests/Feature/Import/ProductImportAnalyzeTest.php`

- [ ] **Step 1: Test que falla**

```php
<?php

namespace Tests\Feature\Import;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductImportAnalyzeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        Unit::create(['name' => 'Juego', 'symbol' => 'jgo']);
    }

    private function analizar(array $filas): array
    {
        return app(ProductImportService::class)->analyze(array_map(fn ($f) => ImportRow::make($f), $filas));
    }

    private function crear(string $nombre, array $extra = []): array
    {
        return array_merge(['accion' => ImportRow::CREAR, 'nombre' => $nombre, 'categoria' => 'Cintos',
            'precio_compra' => 75, 'precio_venta' => 140, 'stock' => 10, 'stock_minimo' => 2, 'unidad' => 'unidades'], $extra);
    }

    public function test_fila_valida_queda_ok_y_categoria_nueva_avisa(): void
    {
        [$f] = $this->analizar([$this->crear('Cinto repujado')]);

        $this->assertSame(ImportRow::AVISO, $f['estado']);
        $this->assertContains('Categoría nueva: «Cintos».', $f['mensajes']);
        $this->assertTrue($f['incluir']);
    }

    public function test_categoria_existente_sin_tildes_queda_ok(): void
    {
        Category::create(['name' => 'Cíntos', 'slug' => 'cintos']);

        [$f] = $this->analizar([$this->crear('Cinto repujado', ['categoria' => 'cintos'])]);

        $this->assertSame(ImportRow::OK, $f['estado']);
    }

    public function test_errores_bloquean(): void
    {
        $filas = $this->analizar([
            $this->crear('Sin precio', ['precio_venta' => null]),
            $this->crear('Unidad rara', ['unidad' => 'toneladas']),
            $this->crear(''),
        ]);

        foreach ($filas as $f) {
            $this->assertSame(ImportRow::ERROR, $f['estado'], json_encode($f));
        }
    }

    public function test_existente_se_excluye_y_repetido_en_archivo_avisa(): void
    {
        Product::factory()->create(['name' => 'Cinto Repujado']);

        $filas = $this->analizar([
            $this->crear('cinto  repujado'),
            $this->crear('Billetera'),
            $this->crear('Billetera', ['precio_venta' => 160]),
        ]);

        $this->assertSame(ImportRow::EXISTE, $filas[0]['estado']);
        $this->assertFalse($filas[0]['incluir']);
        $this->assertSame(ImportRow::AVISO, $filas[2]['estado']);
        $this->assertTrue(collect($filas[2]['mensajes'])->contains(fn ($m) => str_contains($m, 'repite')));
    }

    public function test_sin_minimo_ni_unidad_usa_defectos_con_aviso(): void
    {
        [$f] = $this->analizar([$this->crear('Funda', ['stock_minimo' => null, 'unidad' => null, 'categoria' => 'X'])]);

        $this->assertSame(ImportRow::AVISO, $f['estado']);
        $this->assertSame(1, $f['stock_minimo']);
        $this->assertNotNull($f['unit_id']);
    }

    public function test_aumento_encuentra_el_producto_o_da_error(): void
    {
        $p = Product::factory()->create(['name' => 'Cintos cincelados', 'quantity' => 27]);

        $filas = $this->analizar([
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'cintos cincelados', 'incremento' => 60, 'precio_compra' => 57],
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'No existe', 'incremento' => 5],
        ]);

        $this->assertSame(ImportRow::AUMENTO, $filas[0]['estado']);
        $this->assertSame($p->id, $filas[0]['product_id']);
        $this->assertSame(ImportRow::ERROR, $filas[1]['estado']);
    }

    public function test_compra_mayor_que_venta_avisa(): void
    {
        [$f] = $this->analizar([$this->crear('Raro', ['precio_compra' => 200, 'precio_venta' => 100, 'categoria' => 'X'])]);

        $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, 'mayor que el de venta')));
    }
}
```

- [ ] **Step 2: Correr y ver fallar**

Run: `php artisan test tests/Feature/Import/ProductImportAnalyzeTest.php`
Expected: FAIL (`Class "App\Services\Import\ImportRow" not found`).

- [ ] **Step 3: `ImportRow`**

```php
<?php

namespace App\Services\Import;

/**
 * Forma de una fila de importación. Es un array (no un objeto) para que viva
 * tal cual en una propiedad de Livewire y se pueda editar en la tabla.
 *
 * Entrada: accion, nombre, categoria, unidad, precio_compra, precio_venta (Bs),
 * stock, stock_minimo, incremento, ref (de dónde salió: "fila 3", "audio #12").
 * Salida de analyze(): estado, mensajes[], incluir, unit_id, product_id.
 */
final class ImportRow
{
    public const CREAR = 'crear';
    public const AUMENTAR = 'aumentar';

    public const OK = 'ok';
    public const AVISO = 'aviso';
    public const ERROR = 'error';
    public const EXISTE = 'existe';
    public const AUMENTO = 'aumento';

    /** @return array<string,mixed> */
    public static function make(array $f): array
    {
        $accion = ($f['accion'] ?? self::CREAR) === self::AUMENTAR ? self::AUMENTAR : self::CREAR;

        return [
            'ref' => (string) ($f['ref'] ?? ''),
            'accion' => $accion,
            'nombre' => trim((string) ($f['nombre'] ?? '')),
            'categoria' => trim((string) ($f['categoria'] ?? '')),
            'unidad' => isset($f['unidad']) && trim((string) $f['unidad']) !== '' ? trim((string) $f['unidad']) : null,
            'precio_compra' => $f['precio_compra'] ?? null,
            'precio_venta' => $f['precio_venta'] ?? null,
            'stock' => $f['stock'] ?? null,
            'stock_minimo' => $f['stock_minimo'] ?? null,
            'incremento' => $f['incremento'] ?? null,
            'incluir' => (bool) ($f['incluir'] ?? true),
            'estado' => self::OK,
            'mensajes' => [],
            'unit_id' => null,
            'product_id' => null,
        ];
    }
}
```

- [ ] **Step 4: Servicio con `analyze()`**

```php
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
```

- [ ] **Step 5: Correr y ver pasar**

Run: `php artisan test tests/Feature/Import/ProductImportAnalyzeTest.php`
Expected: PASS (7 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Services/Import/ImportRow.php app/Services/Import/ProductImportService.php tests/Feature/Import/ProductImportAnalyzeTest.php
git commit -m "feat(import): analizar filas de importación sin escribir nada"
```

### Task 4: `apply()` todo-o-nada + comando como envoltorio

**Files:**
- Create: `app/Services/Import/ImportException.php`
- Modify: `app/Services/Import/ProductImportService.php` (agregar `apply`)
- Create: `app/Services/Import/Readers/InventoryJsonReader.php`
- Modify: `app/Console/Commands/ImportarProductosJson.php` (reescribir como envoltorio)
- Test: `tests/Feature/Import/ProductImportApplyTest.php` (+ el test existente `tests/Feature/Products/ImportarProductosJsonTest.php` debe seguir pasando)

- [ ] **Step 1: Test que falla**

```php
<?php

namespace Tests\Feature\Import;

use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductImportBatch;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductImportApplyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $w = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM', 'is_default' => true]);
        Location::create(['name' => 'Tienda', 'code' => 'TDA', 'warehouse_id' => $w->id, 'is_default' => true]);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    private function svc(): ProductImportService
    {
        return app(ProductImportService::class);
    }

    private function filas(array $filas): array
    {
        return $this->svc()->analyze(array_map(fn ($f) => ImportRow::make($f), $filas));
    }

    private function crear(string $nombre, array $extra = []): array
    {
        return array_merge(['accion' => ImportRow::CREAR, 'nombre' => $nombre, 'categoria' => 'Cintos',
            'precio_compra' => 50, 'precio_venta' => 110.5, 'stock' => 20, 'stock_minimo' => 2, 'unidad' => 'unidades'], $extra);
    }

    public function test_crea_productos_completos_y_registra_el_lote(): void
    {
        $batch = $this->svc()->apply($this->filas([$this->crear('Cinto A'), $this->crear('Cinto B')]), $this->user, 'inv.json');

        $this->assertSame(2, Product::count());
        $p = Product::with('stocks')->where('name', 'Cinto A')->sole();
        $this->assertSame(11050, (int) $p->selling_price);
        $this->assertSame(20, (int) $p->stocks->sum('quantity'));
        $this->assertSame(ProductImportBatch::APLICADO, $batch->status);
        $this->assertSame(2, $batch->summary['creados']);
        $this->assertSame(1, $batch->summary['categorias_nuevas']);
        $this->assertCount(2, $batch->effects['creados']);
        $this->assertSame([Category::first()->id], $batch->effects['categorias']);
    }

    public function test_aumento_suma_stock_y_cambia_solo_los_precios_dados(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cinto A', ['stock' => 27])]), $this->user, 'a');

        $batch = $this->svc()->apply($this->filas([
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'cinto a', 'incremento' => 60, 'precio_compra' => 57],
        ]), $this->user, 'b');

        $p = Product::with('stocks')->sole();
        $this->assertSame(87, (int) $p->quantity);
        $this->assertSame(87, (int) $p->stocks->sum('quantity'));
        $this->assertSame(5700, (int) $p->purchase_price);
        $this->assertSame(11050, (int) $p->selling_price);
        $this->assertSame(27, $batch->effects['aumentos'][0]['antes']['quantity']);
    }

    public function test_filas_excluidas_y_existentes_no_se_tocan(): void
    {
        $filas = $this->filas([$this->crear('Cinto A'), $this->crear('Cinto B')]);
        $filas[1]['incluir'] = false;

        $this->svc()->apply($filas, $this->user, 'x');

        $this->assertSame(['Cinto A'], Product::pluck('name')->all());
    }

    public function test_una_fila_incluida_con_error_no_guarda_nada(): void
    {
        $this->expectException(ImportException::class);

        try {
            $this->svc()->apply($this->filas([$this->crear('Bueno'), $this->crear('Malo', ['precio_venta' => 'ciento'])]), $this->user, 'x');
        } finally {
            $this->assertSame(0, Product::count());
            $this->assertSame(0, ProductImportBatch::count());
        }
    }

    public function test_revalida_dentro_de_la_transaccion(): void
    {
        $filas = $this->filas([$this->crear('Cinto A')]);   // analizado cuando no existía
        Product::factory()->create(['name' => 'Cinto A']);   // alguien lo creó entre la vista previa y el confirmar

        $batch = $this->svc()->apply($filas, $this->user, 'x');

        $this->assertSame(1, Product::where('name', 'Cinto A')->count(), 'No se duplica.');
        $this->assertSame(0, $batch->summary['creados']);
    }

    public function test_sin_nada_para_aplicar_avisa(): void
    {
        $this->expectException(ImportException::class);
        $filas = $this->filas([$this->crear('A')]);
        $filas[0]['incluir'] = false;

        $this->svc()->apply($filas, $this->user, 'x');
    }
}
```

- [ ] **Step 2: Correr y ver fallar**

Run: `php artisan test tests/Feature/Import/ProductImportApplyTest.php`
Expected: FAIL (`Class "App\Services\Import\ImportException" not found`).

- [ ] **Step 3: `ImportException`**

```php
<?php

namespace App\Services\Import;

use RuntimeException;

/** No se aplicó nada. `filas` dice cuáles y por qué, para mostrarlas en pantalla. */
class ImportException extends RuntimeException
{
    /** @param list<string> $detalles */
    public function __construct(string $mensaje, public readonly array $detalles = [])
    {
        parent::__construct($mensaje);
    }
}
```

- [ ] **Step 4: `apply()` en el servicio**

Agregar a `ProductImportService` (y `use App\DTOs\ProductData; use App\Models\ProductImportBatch; use App\Models\User; use Illuminate\Support\Facades\DB;`):

```php
    /**
     * Aplica las filas incluidas. Todo o nada: vuelve a analizar DENTRO de la
     * transacción (lo que mostró la vista previa puede haber cambiado) y, si
     * alguna fila incluida da error, no guarda nada.
     *
     * @param list<array<string,mixed>> $filas
     */
    public function apply(array $filas, User $user, string $origen): ProductImportBatch
    {
        if (count($filas) > self::MAX_FILAS) {
            throw new ImportException('El archivo tiene más de '.self::MAX_FILAS.' filas. Partilo en varios.');
        }

        return DB::transaction(function () use ($filas, $user, $origen) {
            $filas = $this->analyze($filas);
            $incluidas = array_values(array_filter($filas, fn ($f) => $f['incluir'] && $f['estado'] !== ImportRow::EXISTE));

            $errores = array_values(array_filter($incluidas, fn ($f) => $f['estado'] === ImportRow::ERROR));
            if ($errores !== []) {
                throw new ImportException(
                    'Hay filas con errores. Corregilas o desmarcalas.',
                    array_map(fn ($f) => trim(($f['ref'] ?: $f['nombre']).': '.implode(' ', $f['mensajes'])), $errores)
                );
            }
            if ($incluidas === []) {
                throw new ImportException('No hay filas para importar.');
            }

            $efectos = ['creados' => [], 'aumentos' => [], 'categorias' => []];

            foreach ($incluidas as $f) {
                if ($f['accion'] === ImportRow::AUMENTAR) {
                    $efectos['aumentos'][] = $this->aplicarAumento($f);

                    continue;
                }
                $categoriaNueva = $this->categorias->findByName($f['categoria']) === null;
                $categoria = $this->categorias->findOrCreateByName($f['categoria']);
                if ($categoriaNueva) {
                    $efectos['categorias'][] = $categoria->id;
                }

                $producto = $this->productos->createProduct(new ProductData(
                    category_id: $categoria->id,
                    unit_id: (int) $f['unit_id'],
                    sku: null,
                    name: $f['nombre'],
                    purchase_price: $this->centavos($f['precio_compra']),
                    selling_price: $this->centavos($f['precio_venta']),
                    quantity: (int) $f['stock'],
                    min_stock: (int) $f['stock_minimo'],
                    is_active: true,
                    description: null,
                    notes: 'Importado'.($f['ref'] !== '' ? " ({$f['ref']})" : '').'.',
                ));
                $efectos['creados'][] = ['product_id' => $producto->id, 'quantity' => (int) $f['stock']];
            }

            return ProductImportBatch::create([
                'user_id' => $user->id,
                'source_name' => $origen,
                'status' => ProductImportBatch::APLICADO,
                'summary' => [
                    'creados' => count($efectos['creados']),
                    'aumentos' => count($efectos['aumentos']),
                    'categorias_nuevas' => count($efectos['categorias']),
                    'omitidos' => count($filas) - count($incluidas),
                ],
                'effects' => $efectos,
            ]);
        });
    }

    /** Mismo camino que editar el producto en el formulario: stock actual + incremento. */
    private function aplicarAumento(array $f): array
    {
        $p = Product::with('stocks')->findOrFail($f['product_id']);
        $antes = ['quantity' => (int) $p->quantity, 'purchase_price' => (int) $p->purchase_price, 'selling_price' => (int) $p->selling_price];
        $despues = [
            'quantity' => $antes['quantity'] + (int) $f['incremento'],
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
        return (int) round(((float) $bs) * 100);
    }
```

- [ ] **Step 5: Lector del JSON de audios**

`app/Services/Import/Readers/InventoryJsonReader.php`:

```php
<?php

namespace App\Services\Import\Readers;

use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;

/**
 * JSON que sale de transcribir audios de inventario:
 * productos_nuevos[] (nombre, categoria, precio_compra, precio_venta, stock,
 * stock_minimo, unidad_medida, numero_audio) y
 * actualizaciones_productos_existentes[] (nombre, incremento_stock,
 * nuevo_precio_compra, nuevo_precio_venta).
 */
class InventoryJsonReader
{
    /** @return list<array<string,mixed>> */
    public function read(string $ruta): array
    {
        $datos = json_decode((string) file_get_contents($ruta), true);
        if (! is_array($datos) || (! isset($datos['productos_nuevos']) && ! isset($datos['actualizaciones_productos_existentes']))) {
            throw new ImportException('El JSON no tiene el formato esperado (productos_nuevos / actualizaciones_productos_existentes).');
        }

        $filas = [];
        foreach ($datos['productos_nuevos'] ?? [] as $i => $p) {
            $filas[] = ImportRow::make([
                'ref' => isset($p['numero_audio']) ? "audio #{$p['numero_audio']}" : 'producto '.($i + 1),
                'accion' => ImportRow::CREAR,
                'nombre' => $p['nombre'] ?? '',
                'categoria' => $p['categoria'] ?? '',
                'unidad' => $p['unidad_medida'] ?? null,
                'precio_compra' => $p['precio_compra'] ?? null,
                'precio_venta' => $p['precio_venta'] ?? null,
                'stock' => $p['stock'] ?? null,
                'stock_minimo' => $p['stock_minimo'] ?? null,
            ]);
        }
        foreach ($datos['actualizaciones_productos_existentes'] ?? [] as $i => $a) {
            $filas[] = ImportRow::make([
                'ref' => 'aumento '.($i + 1),
                'accion' => ImportRow::AUMENTAR,
                'nombre' => $a['nombre'] ?? '',
                'incremento' => $a['incremento_stock'] ?? null,
                'precio_compra' => $a['nuevo_precio_compra'] ?? null,
                'precio_venta' => $a['nuevo_precio_venta'] ?? null,
            ]);
        }

        return $filas;
    }
}
```

- [ ] **Step 6: Comando como envoltorio**

Reemplazar el contenido de `app/Console/Commands/ImportarProductosJson.php` por:

```php
<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use App\Services\Import\Readers\InventoryJsonReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Herramienta de soporte: misma lógica que la pantalla web Productos →
 * Importar. Simula por defecto; --confirmar guarda todo o nada.
 */
class ImportarProductosJson extends Command
{
    protected $signature = 'productos:importar-json
        {archivo : Ruta al JSON}
        {--usuario= : Email del usuario que queda como autor en la bitácora}
        {--confirmar : Guardar de verdad (sin esto solo simula)}';

    protected $description = 'Importa productos nuevos y aumentos de stock desde el JSON de inventario por audios (simula por defecto)';

    public function handle(ProductImportService $servicio, InventoryJsonReader $lector): int
    {
        $ruta = (string) $this->argument('archivo');
        if (! is_file($ruta)) {
            $this->error("No existe el archivo: {$ruta}");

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

        try {
            $filas = $servicio->analyze($lector->read($ruta));
            foreach ($filas as $f) {
                if ($f['mensajes'] !== []) {
                    $this->line('  - '.($f['ref'] ?: $f['nombre']).' «'.$f['nombre'].'»: '.implode(' ', $f['mensajes']));
                }
            }

            DB::beginTransaction();
            $batch = $servicio->apply($filas, $usuario, basename($ruta));
            $confirmar ? DB::commit() : DB::rollBack();
        } catch (ImportException $e) {
            DB::rollBack();
            $this->error('Error, no se guardó nada: '.$e->getMessage());
            foreach ($e->detalles as $d) {
                $this->line("  - {$d}");
            }

            return self::FAILURE;
        }

        $s = $batch->summary;
        $this->newLine();
        $this->info(($confirmar ? 'Guardado' : 'Simulado').": {$s['creados']} creados, {$s['omitidos']} omitidos, {$s['aumentos']} aumentos de stock, {$s['categorias_nuevas']} categorías nuevas.");
        if (! $confirmar) {
            $this->line('Para guardar, repetir con --confirmar.');
        }

        return self::SUCCESS;
    }
}
```

> El servicio ahora marca como **error** un aumento sobre un producto inexistente (antes era aviso y se saltaba). Para que el comando mantenga el comportamiento probado (avisar y seguir), las filas de aumento en error se excluyen antes de aplicar. Agregar justo antes de `DB::beginTransaction();`:
>
> ```php
>             foreach ($filas as $i => $f) {
>                 if ($f['accion'] === ImportRow::AUMENTAR && $f['estado'] === ImportRow::ERROR) {
>                     $filas[$i]['incluir'] = false;
>                     $this->line("  - Aumento «{$f['nombre']}» NO existe en el sistema, no se aplica. Revisar a mano.");
>                 }
>             }
> ```

- [ ] **Step 7: Ajustar el test viejo del comando a los textos nuevos**

En `tests/Feature/Products/ImportarProductosJsonTest.php`:
- `expectsOutputToContain('Simulado: 1 creados')` sigue valiendo.
- `'ya existe'` → reemplazar por `'Ya existe'`.
- `'se repite en el archivo'` → reemplazar por `'se repite en el archivo'` (igual).
- `'sin unidad de medida'` → reemplazar por `'Sin unidad'`.
- `'sin stock mínimo'` → reemplazar por `'Sin stock mínimo'`.
- `'"Cintos cincelados" NO existe'` → reemplazar por `'Aumento «Cintos cincelados» NO existe'`.
- `'no se guardó nada'` sigue valiendo.

- [ ] **Step 8: Correr y ver pasar**

Run: `php artisan test tests/Feature/Import tests/Feature/Products/ImportarProductosJsonTest.php`
Expected: PASS todo.

- [ ] **Step 9: Commit**

```bash
git add app/Services/Import app/Console/Commands/ImportarProductosJson.php tests/Feature/Import/ProductImportApplyTest.php tests/Feature/Products/ImportarProductosJsonTest.php
git commit -m "feat(import): aplicar importación todo-o-nada con lote; el comando usa el servicio"
```

### Task 5: Deshacer un lote

**Files:**
- Modify: `app/Services/Import/ProductImportService.php` (agregar `undo`)
- Test: `tests/Feature/Import/ProductImportUndoTest.php`

Reglas: se deshace **todo o nada**. Un producto creado se elimina (soft delete vía `ProductService::deleteProduct`) solo si no tiene compras/ventas y su stock sigue igual al importado. Un aumento se revierte a `antes` solo si stock y precios siguen en `despues`. Las categorías creadas por el lote se borran si quedaron sin productos activos; si no se pueden borrar (otros productos), se dejan y se avisa.

- [ ] **Step 1: Test que falla**

```php
<?php

namespace Tests\Feature\Import;

use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductImportBatch;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductImportUndoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $w = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM', 'is_default' => true]);
        Location::create(['name' => 'Tienda', 'code' => 'TDA', 'warehouse_id' => $w->id, 'is_default' => true]);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    private function aplicar(array $filas): ProductImportBatch
    {
        $s = app(ProductImportService::class);

        return $s->apply($s->analyze(array_map(fn ($f) => ImportRow::make($f), $filas)), $this->user, 'x');
    }

    private function crear(string $nombre, string $cat = 'Cintos'): array
    {
        return ['nombre' => $nombre, 'categoria' => $cat, 'precio_compra' => 50, 'precio_venta' => 100, 'stock' => 10, 'stock_minimo' => 1, 'unidad' => 'unidades'];
    }

    public function test_deshace_productos_categorias_y_aumentos(): void
    {
        $this->aplicar([$this->crear('Base', 'Viejas')]);
        $lote = $this->aplicar([
            $this->crear('Nuevo A'),
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Base', 'incremento' => 5, 'precio_venta' => 120],
        ]);

        $avisos = app(ProductImportService::class)->undo($lote, $this->user);

        $this->assertSame(['Base'], Product::pluck('name')->all());
        $base = Product::sole();
        $this->assertSame(10, (int) $base->quantity);
        $this->assertSame(10000, (int) $base->selling_price);
        $this->assertNull(Category::where('name', 'Cintos')->first(), 'La categoría creada por el lote quedó vacía y se borra.');
        $this->assertSame(ProductImportBatch::DESHECHO, $lote->fresh()->status);
        $this->assertIsArray($avisos);
    }

    public function test_no_deshace_si_un_producto_cambio_despues(): void
    {
        $lote = $this->aplicar([$this->crear('Nuevo A'), $this->crear('Nuevo B')]);
        $b = Product::where('name', 'Nuevo B')->sole();
        $b->stocks()->update(['quantity' => 7]);   // se vendió o ajustó
        $b->update(['quantity' => 7]);

        try {
            app(ProductImportService::class)->undo($lote, $this->user);
            $this->fail('Debió bloquear.');
        } catch (ImportException $e) {
            $this->assertTrue(collect($e->detalles)->contains(fn ($d) => str_contains($d, 'Nuevo B')));
        }

        $this->assertSame(2, Product::count(), 'Todo o nada: no se borró ninguno.');
        $this->assertSame(ProductImportBatch::APLICADO, $lote->fresh()->status);
    }

    public function test_no_se_deshace_dos_veces(): void
    {
        $lote = $this->aplicar([$this->crear('Nuevo A')]);
        app(ProductImportService::class)->undo($lote, $this->user);

        $this->expectException(ImportException::class);
        app(ProductImportService::class)->undo($lote->fresh(), $this->user);
    }
}
```

- [ ] **Step 2: Correr y ver fallar**

Run: `php artisan test tests/Feature/Import/ProductImportUndoTest.php`
Expected: FAIL (`Call to undefined method ...::undo()`).

- [ ] **Step 3: `undo()`**

Agregar a `ProductImportService` (y `use App\Models\Category;`):

```php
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

            foreach ($efectos['creados'] ?? [] as $c) {
                $p = Product::find($c['product_id']);
                if (! $p) {
                    continue; // ya lo borraron a mano
                }
                if ($p->saleItems()->exists() || $p->purchaseItems()->exists()) {
                    $bloqueos[] = "«{$p->name}» ya tiene ventas o compras.";
                } elseif ((int) $p->quantity !== (int) $c['quantity']) {
                    $bloqueos[] = "«{$p->name}» cambió de stock ({$c['quantity']} → {$p->quantity}).";
                }
            }
            foreach ($efectos['aumentos'] ?? [] as $a) {
                $p = Product::find($a['product_id']);
                $ahora = $p ? ['quantity' => (int) $p->quantity, 'purchase_price' => (int) $p->purchase_price, 'selling_price' => (int) $p->selling_price] : null;
                if ($ahora !== $a['despues']) {
                    $bloqueos[] = '«'.($p->name ?? "#{$a['product_id']}").'» cambió después del aumento.';
                }
            }
            if ($bloqueos !== []) {
                throw new ImportException('No se puede deshacer: hubo movimientos después de importar.', $bloqueos);
            }

            foreach ($efectos['creados'] ?? [] as $c) {
                if ($p = Product::find($c['product_id'])) {
                    $this->productos->deleteProduct($p);
                }
            }
            foreach ($efectos['aumentos'] ?? [] as $a) {
                $this->guardarValores(Product::with('stocks')->findOrFail($a['product_id']), $a['antes']);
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
                    Product::onlyTrashed()->where('category_id', $id)->update(['category_id' => null]);
                    $cat->delete();
                }
            }

            $batch->update(['status' => ProductImportBatch::DESHECHO, 'undone_at' => now(), 'undone_by' => $user->id]);

            return $avisos;
        });
    }
```

> **Verificar antes de correr:** si `products.category_id` es NOT NULL o tiene FK `restrict`, la línea `onlyTrashed()->update(['category_id' => null])` fallará. En ese caso, reemplazar esa línea y el `$cat->delete()` por dejar la categoría y agregar `$avisos[] = "La categoría «{$cat->name}» quedó vacía; podés borrarla desde Categorías.";`, y en el test cambiar la aserción de la categoría por `assertSame(0, Category::where('name','Cintos')->first()->products()->count())`. Revisar con `grep -n "category_id" database/migrations/*products*`.

- [ ] **Step 4: Correr y ver pasar**

Run: `php artisan test tests/Feature/Import`
Expected: PASS todo.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Import/ProductImportService.php tests/Feature/Import/ProductImportUndoTest.php
git commit -m "feat(import): deshacer un lote completo si nada cambió después"
```

### Task 6: Excel/CSV + plantilla

**Files:**
- Create: `app/Services/Import/Readers/SpreadsheetReader.php`
- Create: `app/Services/Import/ImportTemplate.php`
- Test: `tests/Feature/Import/SpreadsheetReaderTest.php`

Columnas de la plantilla (fila 1 = encabezados, se aceptan en cualquier orden y sin tildes/mayúsculas): `accion` (crear/aumentar, vacío = crear), `nombre`, `categoria`, `unidad`, `precio_compra`, `precio_venta`, `stock`, `stock_minimo`, `aumentar_stock`.

- [ ] **Step 1: Test que falla**

```php
<?php

namespace Tests\Feature\Import;

use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ImportTemplate;
use App\Services\Import\Readers\SpreadsheetReader;
use Tests\TestCase;

class SpreadsheetReaderTest extends TestCase
{
    private function csv(string $contenido): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'imp').'.csv';
        file_put_contents($ruta, $contenido);

        return $ruta;
    }

    public function test_lee_csv_con_encabezados_en_cualquier_orden_y_con_tildes(): void
    {
        $ruta = $this->csv("Nombre,Categoría,Precio Venta,Precio Compra,Stock,Unidad\nCinto,Cintos,140,75,10,unidades\n,,,,,\n");

        $filas = app(SpreadsheetReader::class)->read($ruta);

        $this->assertCount(1, $filas, 'Las filas vacías se ignoran.');
        $this->assertSame('Cinto', $filas[0]['nombre']);
        $this->assertSame('140', (string) $filas[0]['precio_venta']);
        $this->assertSame(ImportRow::CREAR, $filas[0]['accion']);
        $this->assertSame('fila 2', $filas[0]['ref']);
    }

    public function test_fila_de_aumento(): void
    {
        $ruta = $this->csv("accion,nombre,aumentar_stock\naumentar,Cintos cincelados,60\n");

        [$f] = app(SpreadsheetReader::class)->read($ruta);

        $this->assertSame(ImportRow::AUMENTAR, $f['accion']);
        $this->assertSame('60', (string) $f['incremento']);
    }

    public function test_sin_columna_nombre_es_error_claro(): void
    {
        $this->expectException(ImportException::class);
        app(SpreadsheetReader::class)->read($this->csv("producto,precio\nX,1\n"));
    }

    public function test_la_plantilla_se_puede_volver_a_leer(): void
    {
        $ruta = app(ImportTemplate::class)->crear();

        $filas = app(SpreadsheetReader::class)->read($ruta);

        $this->assertNotEmpty($filas);
        $this->assertSame('Billetera de cuero (ejemplo)', $filas[0]['nombre']);
    }
}
```

- [ ] **Step 2: Correr y ver fallar**

Run: `php artisan test tests/Feature/Import/SpreadsheetReaderTest.php`
Expected: FAIL (clase no existe).

- [ ] **Step 3: Lector**

```php
<?php

namespace App\Services\Import\Readers;

use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/** XLSX o CSV con la fila 1 de encabezados (ver ImportTemplate). */
class SpreadsheetReader
{
    /** encabezado normalizado => campo de ImportRow */
    private const COLUMNAS = [
        'accion' => 'accion',
        'nombre' => 'nombre', 'producto' => 'nombre',
        'categoria' => 'categoria',
        'unidad' => 'unidad', 'unidad_de_medida' => 'unidad',
        'precio_compra' => 'precio_compra', 'precio_de_compra' => 'precio_compra', 'costo' => 'precio_compra',
        'precio_venta' => 'precio_venta', 'precio_de_venta' => 'precio_venta',
        'stock' => 'stock', 'cantidad' => 'stock',
        'stock_minimo' => 'stock_minimo', 'minimo' => 'stock_minimo',
        'aumentar_stock' => 'incremento', 'incremento' => 'incremento',
    ];

    /** @return list<array<string,mixed>> */
    public function read(string $ruta, ?string $extension = null): array
    {
        $extension = strtolower($extension ?? pathinfo($ruta, PATHINFO_EXTENSION));
        $reader = $extension === 'xlsx' ? new XlsxReader() : new CsvReader();
        $reader->open($ruta);

        $mapa = null;
        $filas = [];
        try {
            foreach ($reader->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $n => $row) {
                    $valores = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row->toArray());
                    if ($mapa === null) {
                        $mapa = $this->mapear($valores);

                        continue;
                    }
                    if (array_filter($valores, fn ($v) => $v !== null && $v !== '') === []) {
                        continue;
                    }
                    $datos = ['ref' => "fila {$n}"];
                    foreach ($mapa as $i => $campo) {
                        $datos[$campo] = ($valores[$i] ?? '') === '' ? null : $valores[$i];
                    }
                    $datos['accion'] = Str::of((string) ($datos['accion'] ?? ''))->ascii()->lower()->startsWith('aument')
                        ? ImportRow::AUMENTAR : ImportRow::CREAR;
                    $filas[] = ImportRow::make($datos);
                }
                break; // solo la primera hoja
            }
        } finally {
            $reader->close();
        }

        return $filas;
    }

    /** @return array<int,string> índice de columna => campo */
    private function mapear(array $encabezados): array
    {
        $mapa = [];
        foreach ($encabezados as $i => $h) {
            $clave = Str::of((string) $h)->ascii()->lower()->squish()->replace(' ', '_')->toString();
            if (isset(self::COLUMNAS[$clave])) {
                $mapa[$i] = self::COLUMNAS[$clave];
            }
        }
        if (! in_array('nombre', $mapa, true)) {
            throw new ImportException('No encontré la columna «nombre». Usá la plantilla (botón «Descargar plantilla»).');
        }

        return $mapa;
    }
}
```

- [ ] **Step 4: Plantilla**

```php
<?php

namespace App\Services\Import;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** Plantilla XLSX para cargar productos desde Excel. */
class ImportTemplate
{
    public const ENCABEZADOS = ['accion', 'nombre', 'categoria', 'unidad', 'precio_compra', 'precio_venta', 'stock', 'stock_minimo', 'aumentar_stock'];

    /** @return string ruta del archivo temporal */
    public function crear(): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        $w = new Writer();
        $w->openToFile($ruta);
        $w->addRow(Row::fromValues(self::ENCABEZADOS));
        $w->addRow(Row::fromValues(['crear', 'Billetera de cuero (ejemplo)', 'Billeteras', 'unidad', 80, 130, 8, 2, '']));
        $w->addRow(Row::fromValues(['aumentar', 'Nombre exacto de un producto que ya existe (ejemplo)', '', '', '', 150, '', '', 60]));
        $w->close();

        return $ruta;
    }
}
```

- [ ] **Step 5: Correr y ver pasar**

Run: `php artisan test tests/Feature/Import/SpreadsheetReaderTest.php`
Expected: PASS (4).

- [ ] **Step 6: Commit**

```bash
git add app/Services/Import/Readers/SpreadsheetReader.php app/Services/Import/ImportTemplate.php tests/Feature/Import/SpreadsheetReaderTest.php
git commit -m "feat(import): leer Excel/CSV y plantilla descargable"
```

### Task 7: Pantalla web (subir → revisar → confirmar → deshacer)

**Files:**
- Create: `app/Livewire/Products/ProductImport.php`
- Create: `resources/views/livewire/products/product-import.blade.php`
- Create: `resources/views/products/import.blade.php`
- Create: `app/Http/Controllers/ProductImportTemplateController.php`
- Modify: `routes/web.php` (junto a `Route::view('products', ...)`, ~línea 56)
- Modify: `resources/views/products/index.blade.php` (botón)
- Test: `tests/Feature/Import/ProductImportScreenTest.php`

- [ ] **Step 1: Test que falla**

```php
<?php

namespace Tests\Feature\Import;

use App\Livewire\Products\ProductImport;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductImportBatch;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProductImportScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $w = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM', 'is_default' => true]);
        Location::create(['name' => 'Tienda', 'code' => 'TDA', 'warehouse_id' => $w->id, 'is_default' => true]);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    private function json(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('inv.json', json_encode(['productos_nuevos' => [
            ['numero_audio' => 1, 'nombre' => 'Cinto A', 'categoria' => 'Cintos', 'precio_compra' => 75, 'precio_venta' => 140, 'stock' => 10, 'stock_minimo' => 2, 'unidad_medida' => 'unidades'],
            ['numero_audio' => 2, 'nombre' => 'Cinto B', 'categoria' => 'Cintos', 'precio_compra' => 75, 'precio_venta' => 'mucho', 'stock' => 10, 'stock_minimo' => 2, 'unidad_medida' => 'unidades'],
        ]]));
    }

    public function test_la_pagina_exige_permiso(): void
    {
        $this->actingAs(User::factory()->create())->get(route('products.import'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('products.import'))->assertOk();
    }

    public function test_subir_muestra_vista_previa_y_bloquea_si_hay_errores(): void
    {
        Livewire::actingAs($this->admin)->test(ProductImport::class)
            ->set('archivo', $this->json())
            ->call('analizar')
            ->assertSet('paso', 'revisar')
            ->assertCount('filas', 2)
            ->assertSee('Cinto A')
            ->assertSee('precio de venta')
            ->call('confirmar')
            ->assertSee('Hay filas con errores');

        $this->assertSame(0, Product::count());
    }

    public function test_corregir_en_la_tabla_y_confirmar_crea_y_permite_deshacer(): void
    {
        $c = Livewire::actingAs($this->admin)->test(ProductImport::class)
            ->set('archivo', $this->json())
            ->call('analizar')
            ->set('filas.1.precio_venta', '150')
            ->call('reanalizar')
            ->call('confirmar')
            ->assertSet('paso', 'listo');

        $this->assertSame(2, Product::count());
        $lote = ProductImportBatch::sole();

        $c->call('deshacer', $lote->id);

        $this->assertSame(0, Product::count());
    }

    public function test_descargar_plantilla(): void
    {
        $this->actingAs($this->admin)->get(route('products.import.template'))
            ->assertOk()
            ->assertDownload('plantilla-productos.xlsx');
    }
}
```

- [ ] **Step 2: Correr y ver fallar**

Run: `php artisan test tests/Feature/Import/ProductImportScreenTest.php`
Expected: FAIL (ruta `products.import` no existe).

- [ ] **Step 3: Rutas y controlador**

En `routes/web.php`, justo después de `Route::view('products', 'products.index')->name('products.index');`:

```php
        Route::view('products/import', 'products.import')->middleware('can:products.manage')->name('products.import');
        Route::get('products/import/template', \App\Http\Controllers\ProductImportTemplateController::class)
            ->middleware('can:products.manage')->name('products.import.template');
```

`app/Http/Controllers/ProductImportTemplateController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Services\Import\ImportTemplate;

class ProductImportTemplateController extends Controller
{
    public function __invoke(ImportTemplate $plantilla)
    {
        return response()->download($plantilla->crear(), 'plantilla-productos.xlsx')->deleteFileAfterSend();
    }
}
```

`resources/views/products/import.blade.php`:

```blade
<x-app-layout title="Importar productos">
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-foreground leading-tight">Importar productos</h2>
    </x-slot>
    <div class="py-4">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <livewire:products.product-import />
        </div>
    </div>
</x-app-layout>
```

- [ ] **Step 4: Componente Livewire**

`app/Livewire/Products/ProductImport.php`:

```php
<?php

namespace App\Livewire\Products;

use App\Models\ProductImportBatch;
use App\Models\Unit;
use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use App\Services\Import\Readers\InventoryJsonReader;
use App\Services\Import\Readers\SpreadsheetReader;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Productos → Importar. Subir (JSON de audios, Excel o CSV) → revisar en una
 * tabla con los problemas marcados → confirmar (todo o nada) → deshacer.
 */
class ProductImport extends Component
{
    use WithFileUploads;

    public $archivo = null;
    public string $nombreArchivo = '';
    public string $paso = 'subir';          // subir | revisar | listo
    public array $filas = [];
    public bool $soloProblemas = false;
    public array $errores = [];             // detalle cuando no se pudo aplicar
    public ?int $loteId = null;

    public function mount(): void
    {
        abort_unless(auth()->user()->can('products.manage'), 403);
    }

    public function analizar(ProductImportService $servicio): void
    {
        $this->autorizar();
        $this->validate(['archivo' => 'required|file|max:2048|mimes:json,txt,csv,xlsx'], [
            'archivo.required' => 'Elegí un archivo.',
            'archivo.max' => 'El archivo no puede pasar de 2 MB.',
            'archivo.mimes' => 'Tiene que ser JSON, Excel (.xlsx) o CSV.',
        ]);

        $ext = strtolower($this->archivo->getClientOriginalExtension());
        $ruta = $this->archivo->getRealPath();
        try {
            $filas = in_array($ext, ['json', 'txt'], true)
                ? app(InventoryJsonReader::class)->read($ruta)
                : app(SpreadsheetReader::class)->read($ruta, $ext);
        } catch (ImportException $e) {
            $this->addError('archivo', $e->getMessage());

            return;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('archivo', 'No se pudo leer el archivo. ¿Está dañado o en otro formato?');

            return;
        }

        if ($filas === []) {
            $this->addError('archivo', 'El archivo no tiene productos.');

            return;
        }
        if (count($filas) > ProductImportService::MAX_FILAS) {
            $this->addError('archivo', 'Más de '.ProductImportService::MAX_FILAS.' filas: partilo en varios archivos.');

            return;
        }

        $this->nombreArchivo = $this->archivo->getClientOriginalName();
        $this->filas = $servicio->analyze($filas);
        $this->errores = [];
        $this->paso = 'revisar';
    }

    /** Después de editar celdas o cambiar "incluir", recalcula estados. */
    public function reanalizar(ProductImportService $servicio): void
    {
        $this->autorizar();
        $this->filas = $servicio->analyze($this->filas);
    }

    public function excluirConErrores(): void
    {
        foreach ($this->filas as $i => $f) {
            if ($f['estado'] === ImportRow::ERROR) {
                $this->filas[$i]['incluir'] = false;
            }
        }
    }

    public function confirmar(ProductImportService $servicio): void
    {
        $this->autorizar();
        $lock = Cache::lock('import-productos:'.auth()->id(), 120);
        if (! $lock->get()) {
            $this->errores = ['Ya hay una importación en curso.'];

            return;
        }

        try {
            $lote = $servicio->apply($this->filas, auth()->user(), $this->nombreArchivo ?: 'archivo');
            $this->loteId = $lote->id;
            $this->paso = 'listo';
            $this->errores = [];
            $this->dispatch('toast', message: "Listo: {$lote->summary['creados']} productos creados.", type: 'success');
        } catch (ImportException $e) {
            $this->errores = array_merge([$e->getMessage()], $e->detalles);
            $this->filas = $servicio->analyze($this->filas);
        } finally {
            $lock->release();
        }
    }

    public function deshacer(int $loteId, ProductImportService $servicio): void
    {
        $this->autorizar();
        $lote = ProductImportBatch::findOrFail($loteId);
        try {
            $avisos = $servicio->undo($lote, auth()->user());
            $this->dispatch('toast', message: 'Importación deshecha.'.($avisos ? ' '.implode(' ', $avisos) : ''), type: 'success');
        } catch (ImportException $e) {
            $this->errores = array_merge([$e->getMessage()], $e->detalles);
        }
    }

    public function empezarDeNuevo(): void
    {
        $this->reset(['archivo', 'nombreArchivo', 'filas', 'errores', 'loteId', 'soloProblemas']);
        $this->paso = 'subir';
    }

    public function render()
    {
        $resumen = collect($this->filas)->countBy('estado');

        return view('livewire.products.product-import', [
            'unidades' => Unit::orderBy('name')->get(['id', 'name']),
            'resumen' => $resumen,
            'hayErroresIncluidos' => collect($this->filas)->contains(fn ($f) => $f['incluir'] && $f['estado'] === ImportRow::ERROR),
            'lotes' => ProductImportBatch::with('user')->latest()->limit(10)->get(),
        ]);
    }

    private function autorizar(): void
    {
        abort_unless(auth()->user()->can('products.manage'), 403);
    }
}
```

- [ ] **Step 5: Vista**

`resources/views/livewire/products/product-import.blade.php`:

```blade
@php use App\Services\Import\ImportRow; @endphp
<div class="space-y-6">
    {{-- 1. Subir --}}
    @if($paso === 'subir')
        <div class="bg-card rounded-lg border p-6 space-y-4">
            <p class="text-sm text-muted-foreground">
                Subí un <b>Excel (.xlsx)</b>, <b>CSV</b> o el <b>JSON del inventario por audios</b>.
                Nada se guarda hasta que revises y confirmes.
            </p>
            <a href="{{ route('products.import.template') }}" class="text-sm underline">Descargar plantilla de Excel</a>
            <input type="file" wire:model="archivo" accept=".xlsx,.csv,.json,.txt" class="block w-full text-sm">
            <div wire:loading wire:target="archivo" class="text-sm text-muted-foreground">Subiendo…</div>
            <x-input-error :messages="$errors->get('archivo')" />
            <x-primary-button wire:click="analizar" wire:loading.attr="disabled" wire:target="analizar,archivo">
                Revisar archivo
            </x-primary-button>
        </div>
    @endif

    {{-- 2. Revisar --}}
    @if($paso === 'revisar')
        <div class="bg-card rounded-lg border p-4 space-y-3">
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <span class="font-medium">{{ $nombreArchivo }}</span>
                <span>✅ {{ ($resumen[ImportRow::OK] ?? 0) + ($resumen[ImportRow::AVISO] ?? 0) }} para crear</span>
                <span>➕ {{ $resumen[ImportRow::AUMENTO] ?? 0 }} aumentos</span>
                <span>⚠️ {{ $resumen[ImportRow::AVISO] ?? 0 }} con avisos</span>
                <span class="text-red-600">❌ {{ $resumen[ImportRow::ERROR] ?? 0 }} con errores</span>
                <span>⏭️ {{ $resumen[ImportRow::EXISTE] ?? 0 }} ya existen</span>
                <label class="ml-auto flex items-center gap-1">
                    <input type="checkbox" wire:model.live="soloProblemas"> Ver solo con problemas
                </label>
            </div>

            @if($errores)
                <div class="rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800">
                    @foreach($errores as $e)<div>{{ $e }}</div>@endforeach
                </div>
            @endif

            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-muted-foreground">
                            <th class="p-2">Incluir</th><th class="p-2">Origen</th><th class="p-2">Nombre</th>
                            <th class="p-2">Categoría</th><th class="p-2">Unidad</th>
                            <th class="p-2">Compra Bs</th><th class="p-2">Venta Bs</th>
                            <th class="p-2">Stock / +</th><th class="p-2">Mín.</th><th class="p-2">Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($filas as $i => $f)
                        @continue($soloProblemas && in_array($f['estado'], [ImportRow::OK, ImportRow::AUMENTO], true))
                        <tr wire:key="fila-{{ $i }}" @class([
                            'border-t',
                            'bg-red-50' => $f['estado'] === ImportRow::ERROR,
                            'bg-amber-50' => $f['estado'] === ImportRow::AVISO,
                            'opacity-50' => ! $f['incluir'],
                        ])>
                            <td class="p-2"><input type="checkbox" wire:model="filas.{{ $i }}.incluir" wire:change="reanalizar"></td>
                            <td class="p-2 text-xs text-muted-foreground">{{ $f['ref'] }}</td>
                            <td class="p-2"><input class="w-56 rounded border px-1" wire:model.blur="filas.{{ $i }}.nombre" wire:change="reanalizar"></td>
                            @if($f['accion'] === ImportRow::AUMENTAR)
                                <td class="p-2 text-xs" colspan="2">Aumento de stock</td>
                            @else
                                <td class="p-2"><input class="w-40 rounded border px-1" wire:model.blur="filas.{{ $i }}.categoria" wire:change="reanalizar"></td>
                                <td class="p-2">
                                    <select class="rounded border px-1" wire:model="filas.{{ $i }}.unidad" wire:change="reanalizar">
                                        <option value="">(por defecto)</option>
                                        @foreach($unidades as $u)<option value="{{ $u->name }}">{{ $u->name }}</option>@endforeach
                                        @if($f['unidad'] && ! $unidades->contains('name', $f['unidad']))
                                            <option value="{{ $f['unidad'] }}">{{ $f['unidad'] }} (no existe)</option>
                                        @endif
                                    </select>
                                </td>
                            @endif
                            <td class="p-2"><input class="w-20 rounded border px-1" wire:model.blur="filas.{{ $i }}.precio_compra" wire:change="reanalizar"></td>
                            <td class="p-2"><input class="w-20 rounded border px-1" wire:model.blur="filas.{{ $i }}.precio_venta" wire:change="reanalizar"></td>
                            <td class="p-2">
                                @if($f['accion'] === ImportRow::AUMENTAR)
                                    <input class="w-16 rounded border px-1" wire:model.blur="filas.{{ $i }}.incremento" wire:change="reanalizar">
                                @else
                                    <input class="w-16 rounded border px-1" wire:model.blur="filas.{{ $i }}.stock" wire:change="reanalizar">
                                @endif
                            </td>
                            <td class="p-2">
                                @if($f['accion'] !== ImportRow::AUMENTAR)
                                    <input class="w-12 rounded border px-1" wire:model.blur="filas.{{ $i }}.stock_minimo" wire:change="reanalizar">
                                @endif
                            </td>
                            <td class="p-2 text-xs">
                                @foreach($f['mensajes'] as $m)<div>{{ $m }}</div>@endforeach
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            <div class="flex flex-wrap gap-2">
                <x-secondary-button wire:click="empezarDeNuevo">Cambiar archivo</x-secondary-button>
                @if($hayErroresIncluidos)
                    <x-secondary-button wire:click="excluirConErrores">Excluir las filas con errores</x-secondary-button>
                @endif
                <x-primary-button wire:click="confirmar" wire:loading.attr="disabled" wire:target="confirmar"
                                  :disabled="$hayErroresIncluidos">
                    <span wire:loading.remove wire:target="confirmar">Confirmar importación</span>
                    <span wire:loading wire:target="confirmar">Importando…</span>
                </x-primary-button>
            </div>
        </div>
    @endif

    {{-- 3. Listo --}}
    @if($paso === 'listo')
        <div class="bg-card rounded-lg border p-6 space-y-3">
            <p class="font-medium">✅ Importación guardada.</p>
            @if($errores)
                <div class="rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800">
                    @foreach($errores as $e)<div>{{ $e }}</div>@endforeach
                </div>
            @endif
            <div class="flex gap-2">
                <a href="{{ route('products.index') }}"><x-primary-button type="button">Ver productos</x-primary-button></a>
                <x-secondary-button wire:click="empezarDeNuevo">Importar otro archivo</x-secondary-button>
            </div>
        </div>
    @endif

    {{-- Historial con deshacer --}}
    @if($lotes->isNotEmpty())
        <div class="bg-card rounded-lg border p-4">
            <h3 class="font-medium mb-2">Últimas importaciones</h3>
            <table class="min-w-full text-sm">
                @foreach($lotes as $l)
                    <tr class="border-t">
                        <td class="p-2">{{ $l->created_at->format('d/m/Y H:i') }}</td>
                        <td class="p-2">{{ $l->source_name }}</td>
                        <td class="p-2">{{ $l->user?->name }}</td>
                        <td class="p-2">{{ $l->summary['creados'] ?? 0 }} creados · {{ $l->summary['aumentos'] ?? 0 }} aumentos</td>
                        <td class="p-2">
                            @if($l->puedeDeshacerse())
                                <x-danger-button wire:click="deshacer({{ $l->id }})"
                                    wire:confirm="¿Deshacer esta importación? Se borran los productos creados y se revierten los aumentos.">
                                    Deshacer
                                </x-danger-button>
                            @else
                                <span class="text-muted-foreground">Deshecha {{ $l->undone_at?->format('d/m H:i') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif
</div>
```

- [ ] **Step 6: Botón en Productos**

En `resources/views/products/index.blade.php`, dentro de `@can('products.manage')`, antes del botón "Importar de recibo":

```blade
                    <a href="{{ route('products.import') }}">
                        <x-secondary-button type="button">
                            <x-heroicon-o-arrow-up-tray class="w-4 h-4 mr-2" />
                            Importar productos
                        </x-secondary-button>
                    </a>
```

- [ ] **Step 7: Correr y ver pasar**

Run: `php artisan test tests/Feature/Import`
Expected: PASS todo. Si `assertSee('precio de venta')` falla por mayúsculas, el texto del error es «Falta o no es válido el precio de venta.»; ajustar solo el texto buscado.

- [ ] **Step 8: Probar a mano**

Run: `php artisan serve` (o Laragon) → Productos → Importar productos → subir `C:/Users/Jose/Downloads/Telegram Desktop/inventario_talabarteria_dona_viky.json` en una base de prueba. Revisar: 89 filas, avisos del audio 2/20/90, corregir una celda, confirmar, ver el lote en el historial, deshacer.

- [ ] **Step 9: Commit**

```bash
git add app/Livewire/Products/ProductImport.php resources/views/livewire/products/product-import.blade.php resources/views/products/import.blade.php app/Http/Controllers/ProductImportTemplateController.php routes/web.php resources/views/products/index.blade.php tests/Feature/Import/ProductImportScreenTest.php
git commit -m "feat(import): pantalla Productos → Importar con vista previa, confirmación y deshacer"
```

### Task 8: Verificación final

- [ ] **Step 1:** `php artisan test` completo. Expected: todo verde (misma cantidad de omitidos que antes).
- [ ] **Step 2:** Actualizar `ops/README-provisioning.md`: sección "Carga inicial de productos" → "Productos → Importar productos (Excel con la plantilla, o el JSON de audios). Ya no hace falta SSH/docker; el comando `productos:importar-json` queda solo como soporte."
- [ ] **Step 3:** Commit `docs(ops): la carga inicial de productos se hace desde la web`.

---

## Self-review (hecho)

- Cobertura: fase 0 (Task 1), servicio analizar/aplicar/deshacer (Tasks 3-5), JSON + Excel/CSV + plantilla (Tasks 4, 6), pantalla con errores marcados, edición en tabla, confirmar todo-o-nada, lock anti doble clic, historial y deshacer (Task 7), permisos `products.manage` en ruta y en cada acción, docs ops (Task 8).
- Fuera de alcance a propósito: subir audios sueltos (fase 2), modo `/cargar` del bot (fase 3), sumar stock desde el bot (se cubre por la importación con `aumentar`).
- Nombres consistentes: `ImportRow::{CREAR,AUMENTAR,OK,AVISO,ERROR,EXISTE,AUMENTO}`, `ProductImportService::{analyze,apply,undo,normalizar,MAX_FILAS}`, `ProductImportBatch::{APLICADO,DESHECHO,puedeDeshacerse}`, `ImportException::$detalles`.
