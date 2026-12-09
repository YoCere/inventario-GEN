<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use App\Services\Import\Readers\InventoryJsonReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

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

        // Simulación y real comparten camino: todo corre dentro de esta transacción
        // (incluido el lote) y solo se confirma con --confirmar.
        DB::beginTransaction();
        try {
            $filas = $servicio->analyze($lector->read($ruta));
            foreach ($filas as $i => $f) {
                if ($f['accion'] === ImportRow::AUMENTAR && $f['estado'] === ImportRow::ERROR) {
                    $filas[$i]['incluir'] = false;
                    $this->line("  - Aumento «{$f['nombre']}»: ".implode(' ', $f['mensajes']).' No se aplica; revisar a mano.');
                } else {
                    foreach ($f['mensajes'] as $mensaje) {
                        $this->line('  - '.($f['ref'] ?: $f['nombre']).' «'.$f['nombre'].'»: '.$mensaje);
                    }
                }
            }

            if (! collect($filas)->contains(fn ($f) => $f['incluir'] && $f['estado'] !== ImportRow::EXISTE)) {
                DB::rollBack();
                $this->info('No hay nada nuevo para importar: todo ya existe o no se puede aplicar.');

                return self::SUCCESS;
            }

            $batch = $servicio->apply($filas, $usuario, basename($ruta));
            $confirmar ? DB::commit() : DB::rollBack();
        } catch (ImportException $e) {
            DB::rollBack();
            $this->error('Error, no se guardó nada: '.$e->getMessage());
            foreach ($e->detalles as $d) {
                $this->line("  - {$d}");
            }

            return self::FAILURE;
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error('Error, no se guardó nada: '.$e->getMessage());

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
