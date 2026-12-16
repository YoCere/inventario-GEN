<?php

namespace App\Livewire\Products;

use App\Models\ProductImportBatch;
use App\Models\Unit;
use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ImportYaGuardada;
use App\Services\Import\ProductImportService;
use App\Services\Import\Readers\InventoryJsonReader;
use App\Services\Import\Readers\SpreadsheetReader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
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
    #[Locked]
    public string $nombreArchivo = '';
    #[Locked]
    public string $paso = 'subir';          // subir | revisar | listo
    public array $filas = [];
    public bool $soloProblemas = false;
    #[Locked]
    public array $errores = [];             // detalle cuando no se pudo aplicar
    #[Locked]
    public ?int $loteId = null;
    #[Locked]
    public string $intento = '';            // identifica esta revisión: confirmarla dos veces no guarda dos veces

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
        $this->intento = (string) Str::uuid();
        $this->soloProblemas = count($this->filas) > 200;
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
        $this->autorizar();
        foreach ($this->filas as $i => $f) {
            if ($f['estado'] === ImportRow::ERROR) {
                $this->filas[$i]['incluir'] = false;
            }
        }
    }

    public function confirmar(ProductImportService $servicio): void
    {
        $this->autorizar();
        // Solo donde PHP impone un tope (web); en CLI/tests es 0 = sin límite y no hay que ponerlo.
        if ((int) ini_get('max_execution_time') > 0) {
            @set_time_limit(110);
        }
        $lock = Cache::lock('import-productos', 120);
        if (! $lock->get()) {
            $this->errores = ['Ya hay una importación en curso.'];

            return;
        }

        try {
            $lote = $servicio->apply($this->filas, auth()->user(), $this->nombreArchivo ?: 'archivo', $this->intento);
            $this->loteId = $lote->id;
            $this->paso = 'listo';
            $this->errores = [];
            $this->dispatch('toast', message: $this->resumenFinal($lote), type: 'success');
        } catch (ImportYaGuardada $e) {
            // Reintento de la misma revisión (se cortó la conexión): ya estaba guardada.
            $this->loteId = $e->lote->id;
            $this->paso = 'listo';
            $this->errores = [];
        } catch (ImportException $e) {
            $this->errores = array_merge([$e->getMessage()], $e->detalles);
            $this->filas = $servicio->analyze($this->filas);
        } catch (\Throwable $e) {
            report($e);
            $this->errores = ['No se pudo guardar. No se cambió nada. Detalle: '.$e->getMessage()];
        } finally {
            $lock->release();
        }
    }

    public function deshacer(int $loteId, ProductImportService $servicio): void
    {
        $this->autorizar();
        $lote = ProductImportBatch::findOrFail($loteId);
        $lock = Cache::lock('import-productos', 120);
        if (! $lock->get()) {
            $this->errores = ['Ya hay una importación en curso.'];

            return;
        }
        try {
            $avisos = $servicio->undo($lote, auth()->user());
            $this->dispatch('toast', message: 'Importación deshecha.'.($avisos ? ' '.implode(' ', $avisos) : ''), type: 'success');
            if ($this->loteId === $lote->id) {
                $this->empezarDeNuevo();
            } else {
                $this->errores = [];
            }
        } catch (ImportException $e) {
            $this->errores = array_merge([$e->getMessage()], $e->detalles);
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
        } catch (\Throwable $e) {
            report($e);
            $this->errores = ['No se pudo deshacer. No se cambió nada. Detalle: '.$e->getMessage()];
            $this->dispatch('toast', message: 'No se pudo deshacer.', type: 'error');
        } finally {
            $lock->release();
        }
    }

    public function empezarDeNuevo(): void
    {
        $this->autorizar();
        $this->reset(['archivo', 'nombreArchivo', 'filas', 'errores', 'loteId', 'soloProblemas']);
        $this->intento = (string) Str::uuid();
        $this->paso = 'subir';
    }

    /** «2 creados, 1 aumento, 3 omitidos»: solo lo que no es cero. */
    private function resumenFinal(ProductImportBatch $lote): string
    {
        $s = $lote->summary;
        $partes = [];
        if (($s['creados'] ?? 0) > 0) {
            $partes[] = $s['creados'].($s['creados'] === 1 ? ' creado' : ' creados');
        }
        if (($s['aumentos'] ?? 0) > 0) {
            $partes[] = $s['aumentos'].($s['aumentos'] === 1 ? ' aumento' : ' aumentos');
        }
        if (($s['omitidos'] ?? 0) > 0) {
            $partes[] = $s['omitidos'].($s['omitidos'] === 1 ? ' omitido' : ' omitidos');
        }

        return 'Listo: '.($partes === [] ? 'sin cambios' : implode(', ', $partes)).'.';
    }

    public function render()
    {
        $resumen = collect($this->filas)->countBy('estado');

        return view('livewire.products.product-import', [
            'unidades' => Unit::orderBy('name')->get(['id', 'name']),
            'resumen' => $resumen,
            'paraCrear' => collect($this->filas)->filter(fn ($f) => $f['incluir'] && in_array($f['estado'], [ImportRow::OK, ImportRow::AVISO], true))->count(),
            'hayErroresIncluidos' => collect($this->filas)->contains(fn ($f) => $f['incluir'] && $f['estado'] === ImportRow::ERROR),
            'lotes' => ProductImportBatch::with('user')->latest()->limit(10)->get(),
        ]);
    }

    private function autorizar(): void
    {
        abort_unless(auth()->user()->can('products.manage'), 403);
    }
}
