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
