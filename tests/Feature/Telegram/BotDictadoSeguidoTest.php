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
use App\Services\ProductService;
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

    /** @var array<int, array{0:string,1:int,2:?array}> */
    private array $botonesApagados = [];

    private ?int $idDelResumen = null;
    private int $ultimoId = 100;

    protected function setUp(): void
    {
        parent::setUp();

        $telegram = Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('sendMessage')->andReturnUsing(function (string $chatId, string $text) {
            $this->enviados[] = $text;
            $id = ++$this->ultimoId;
            if (str_contains($text, 'Revisá antes de guardar')) {
                $this->idDelResumen = $id;
            }

            return ['ok' => true, 'result' => ['message_id' => $id]];
        });
        $telegram->shouldReceive('sendChatAction')->andReturn([]);
        $telegram->shouldReceive('answerCallbackQuery')->andReturn([]);
        $telegram->shouldReceive('editMessageReplyMarkup')->andReturnUsing(function (string $chatId, int $id, ?array $teclado = null) {
            $this->botonesApagados[] = [$chatId, $id, $teclado];

            return [];
        });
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
        $this->assertCount(
            1,
            array_filter($this->enviados, fn ($t) => str_contains($t, 'Producto creado') && str_contains($t, 'Mate imperial')),
            'Un solo mensaje nombra el producto guardado.'
        );
        $this->assertTrue(
            collect($this->enviados)->contains(fn ($t) => str_contains($t, 'Sigo con el siguiente')),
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

    public function test_si_falla_el_guardado_no_dice_que_faltaban_datos(): void
    {
        $this->altaHastaRevision('Mate imperial');

        $roto = Mockery::mock(ProductService::class);
        $roto->shouldReceive('createProduct')->andThrow(new \Exception('boom'));
        $this->app->instance(ProductService::class, $roto);
        $this->app->forgetInstance(BotHandler::class);
        $this->app->forgetInstance(\App\Services\Telegram\BotProductHandler::class);

        $this->mandarTexto('crear un producto');

        $this->assertSame(0, Product::count());
        $this->assertFalse(
            collect($this->enviados)->contains(fn ($t) => str_contains($t, 'le faltaban datos')),
        );
        $this->assertTrue(
            collect($this->enviados)->contains(fn ($t) => str_contains($t, 'Error al crear')),
        );
        $this->assertTrue(
            collect($this->enviados)->contains(fn ($t) => str_contains($t, 'Mate imperial') && str_contains($t, 'NO se guardó por un error')),
            'Tiene que decir claro cuál alta no se guardó.'
        );
    }

    public function test_al_guardar_el_alta_anterior_se_apagan_los_botones_de_su_resumen(): void
    {
        $this->altaHastaRevision('Mate imperial');
        $idResumen = $this->idDelResumen;
        $this->assertNotNull($idResumen);

        $this->mandarTexto('crear un producto');

        $this->assertContains([self::CHAT, $idResumen, null], $this->botonesApagados, 'El resumen viejo no puede seguir ofreciendo Guardar.');
    }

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

    public function test_si_esperaba_la_foto_del_alta_completa_se_guarda_con_las_fotos_recibidas(): void
    {
        $this->mandarTexto('crear un producto');
        foreach (['Mate imperial', 'mates', '250', '350', '20', '5'] as $t) {
            $this->mandarTexto($t);
        }
        $this->assertSame('nuevo:foto', $this->paso());
        $conv = TelegramConversation::where('chat_id', self::CHAT)->first();
        $conv->update(['data' => array_merge($conv->data, ['fotos' => ['products/ya-recibida.jpg'], 'foto_path' => 'products/ya-recibida.jpg'])]);

        $this->mandarTexto('crear un producto');

        $this->assertSame(['Mate imperial'], Product::pluck('name')->all());
        $this->assertSame('products/ya-recibida.jpg', Product::first()->image_path);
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

    public function test_pedir_descartar_junto_con_un_alta_nueva_no_guarda_la_vieja(): void
    {
        foreach (['cancelar todo y crear un producto', 'quiero empezar de nuevo el producto'] as $frase) {
            foreach ([false, true] as $corrigiendo) {
                $this->altaHastaRevision('Mate imperial');
                if ($corrigiendo) {
                    $this->toqueDeBoton('prod:editar');
                    $this->toqueDeBoton('prod:campo:nombre');
                }
                $this->enviados = [];

                $this->mandarTexto($frase);

                $textos = implode("\n", $this->enviados);
                $this->assertSame(0, Product::count(), $frase);
                $this->assertStringNotContainsString('Producto creado', $textos, $frase);
                $this->assertStringNotContainsString('faltaban datos', $textos, $frase);
                $this->assertStringContainsString('Proceso anterior cancelado', $textos, $frase);
                $this->assertStringStartsWith('nuevo:', (string) $this->paso(), $frase);
            }
        }
    }

    public function test_avisa_que_guardo_un_alta_que_estaba_corrigiendo_y_no_cuando_estaba_en_el_resumen(): void
    {
        $this->altaHastaRevision('Mate imperial');
        $this->toqueDeBoton('prod:editar');
        $this->enviados = [];
        $this->mandarTexto('crear un producto');
        $textos = implode("\n", $this->enviados);
        $this->assertStringContainsString('Estabas corrigiendo «Mate imperial»', $textos);
        $this->assertStringContainsString('lo guardé con los datos que tenía', $textos);

        TelegramConversation::where('chat_id', self::CHAT)->delete();
        $this->altaHastaRevision('Bombilla');
        $this->enviados = [];
        $this->mandarTexto('crear un producto');
        $this->assertStringNotContainsString('Estabas corrigiendo', implode("\n", $this->enviados));
        $this->assertStringContainsString('Sigo con el siguiente', implode("\n", $this->enviados));
    }

    private function toqueDeBoton(string $data): void
    {
        app(BotHandler::class)->dispatch([
            'callback_query' => [
                'id' => 'toque-1',
                'from' => ['id' => (int) self::CHAT],
                'message' => ['message_id' => 4242, 'chat' => ['id' => (int) self::CHAT]],
                'data' => $data,
            ],
        ]);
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
