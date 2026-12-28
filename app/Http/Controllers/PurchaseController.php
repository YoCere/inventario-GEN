<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\DTOs\PurchaseData;
use Illuminate\Http\Request;
use App\Enums\PurchaseStatus;
use App\Services\PurchaseService;
use Illuminate\Support\Facades\Auth;
use App\Exceptions\PurchaseException;
use App\Http\Requests\StorePurchaseRequest;
use App\Http\Requests\UpdatePurchaseRequest;
use App\Http\Requests\ParseReceiptRequest;
use App\Services\Receipt\ReceiptParser;
use App\Services\Receipt\ProductMatcher;
use App\Services\Receipt\ReceiptParseException;
use App\Services\Receipt\ReceiptData;
use App\Services\Receipt\ReceiptLine;
use App\Models\Supplier;
use App\Models\RegularizationReason;

class PurchaseController extends Controller
{
    protected PurchaseService $service;

    public function __construct(PurchaseService $service)
    {
        $this->service = $service;
    }

    public function index()
    {
        return view('purchases.index');
    }

    public function create()
    {
        return view('purchases.create', [
            'purchase' => new Purchase(),
            'statuses' => PurchaseStatus::cases(),
            'reasons' => $this->regularizationReasons(),
        ]);
    }

    private function regularizationReasons()
    {
        return RegularizationReason::where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    public function store(StorePurchaseRequest $request)
    {
        try {
            $proofPath = null;
            if ($request->hasFile('proof_image')) {
                $proofPath = $request->file('proof_image')->store('proofs', 'public');
            }

            $data = $this->withRegularizationReason($request, $request->validated());
            $data['proof_image'] = $proofPath;
            $data['status'] = PurchaseStatus::DRAFT->value; // Force Draft on Create

            $purchaseData = PurchaseData::fromArray($data);

            $purchase = $this->service->createPurchase($purchaseData, Auth::id());

            return redirect()->route('purchases.show', $purchase)
                ->with('success', 'Compra creada correctamente.');

        } catch (PurchaseException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->withInput()->with('error', 'Error al crear la compra: ' . $e->getMessage());
        }
    }

    /** Resuelve el motivo (elegido o escrito en línea, sin duplicar) si la compra es una regularización. */
    private function withRegularizationReason(StorePurchaseRequest|UpdatePurchaseRequest $request, array $data): array
    {
        unset($data['regularization_reason_new']);

        if (! $request->isRegularization()) {
            unset($data['regularization_reason_id'], $data['regularization_note']);

            return $data;
        }

        $new = $request->validated('regularization_reason_new');
        if (filled($new)) {
            $data['regularization_reason_id'] = RegularizationReason::findOrCreateByName($new, Auth::id())->id;
        }

        return $data;
    }

    public function parseReceipt(
        ParseReceiptRequest $request,
        ReceiptParser $parser,
        ProductMatcher $matcher,
    ): \Illuminate\Http\JsonResponse {
        try {
            // Reunir archivos: una sola imagen (`receipt`) y/o varias páginas (`receipts[]`).
            $files = [];
            if ($request->hasFile('receipt')) {
                $files[] = $request->file('receipt');
            }
            foreach ((array) $request->file('receipts', []) as $f) {
                if ($f) {
                    $files[] = $f;
                }
            }

            // Procesar cada página (1 llamada IA c/u, resiliente) y juntar líneas
            // deduplicando por nombre y sumando cantidades.
            $merged = [];
            $purchaseDate = null;
            $supplierName = null;
            $failedPages = 0;

            foreach ($files as $file) {
                try {
                    $data = $parser->parse($file);
                } catch (ReceiptParseException $e) {
                    $failedPages++;
                    continue;
                }

                $purchaseDate = $purchaseDate ?? $data->purchaseDate;
                $supplierName = $supplierName ?? $data->supplierName;

                foreach ($data->lines as $line) {
                    $key = mb_strtolower(trim($line->rawName));
                    if (isset($merged[$key])) {
                        $prev = $merged[$key];
                        $merged[$key] = new ReceiptLine($prev->rawName, $prev->quantity + $line->quantity, $prev->unitPrice);
                    } else {
                        $merged[$key] = $line;
                    }
                }
            }

            if (empty($merged)) {
                throw new ReceiptParseException('No se pudieron leer productos del recibo.');
            }

            $mergedData = new ReceiptData($purchaseDate, $supplierName, array_values($merged));
            $result = $matcher->match($mergedData);

            $supplier = null;
            if ($mergedData->supplierName) {
                $found = Supplier::whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower($mergedData->supplierName) . '%'])->first();
                if ($found) {
                    $supplier = ['id' => $found->id, 'name' => $found->name];
                }
            }

            return response()->json([
                'purchase_date' => $mergedData->purchaseDate,
                'supplier'      => $supplier,
                'matched'       => $result['matched'],
                'unmatched'     => $result['unmatched'],
                'failed_pages'  => $failedPages,
            ]);
        } catch (ReceiptParseException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('parseReceipt error', [
                'exception' => $e::class,
                'message'   => $e->getMessage(),
                'file'      => $e->getFile() . ':' . $e->getLine(),
            ]);
            $detail = config('app.debug') ? ' (' . $e::class . ': ' . $e->getMessage() . ')' : '';
            return response()->json(['error' => 'No se pudo procesar el recibo.' . $detail], 500);
        }
    }

    public function show(Purchase $purchase)
    {
        $purchase->load(['supplier', 'creator', 'items.product.unit', 'regularizationReason']);
        return view('purchases.show', compact('purchase'));
    }

    public function edit(Purchase $purchase)
    {
        if (!in_array($purchase->status, [PurchaseStatus::DRAFT, PurchaseStatus::ORDERED])) {
            abort(403, 'Solo se pueden editar compras en borrador u ordenadas.');
        }

        // Load relationships needed for the form
        $purchase->load('items.product', 'supplier');

        return view('purchases.edit', [
            'purchase' => $purchase,
            'statuses' => PurchaseStatus::cases(),
            'reasons' => $this->regularizationReasons(),
        ]);
    }

    public function update(UpdatePurchaseRequest $request, Purchase $purchase)
    {
        try {
            $proofPath = $purchase->proof_image;
            if ($request->hasFile('proof_image')) {
                $proofPath = $request->file('proof_image')->store('proofs', 'public');
            }

            $data = $this->withRegularizationReason($request, $request->validated());
            $data['proof_image'] = $proofPath;
            $data['status'] = $purchase->status->value; // Preserve existing status

            $purchaseData = PurchaseData::fromArray($data);

            $this->service->updatePurchase($purchase, $purchaseData);

            return redirect()->route('purchases.show', $purchase)
                ->with('success', 'Compra actualizada correctamente.');

        } catch (PurchaseException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->withInput()->with('error', 'Error al actualizar compra: ' . $e->getMessage());
        }
    }

    public function destroy(Purchase $purchase)
    {
        abort_if(!auth()->user()->isAdmin(), 403);

        try {
            $this->service->deletePurchase($purchase);
            return redirect()->route('purchases.index')->with('success', 'Compra eliminada correctamente.');
        } catch (PurchaseException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Error al eliminar compra: ' . $e->getMessage());
        }
    }

    public function markOrdered(Purchase $purchase)
    {
        try {
            $this->service->markAsOrdered($purchase);
            return back()->with('success', 'Compra marcada como solicitada.');
        } catch (PurchaseException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Error al marcar como solicitado: ' . $e->getMessage());
        }
    }

    public function markReceived(Request $request, Purchase $purchase)
    {
        $rules = [];

        // Only validate invoice_number if it's not already set on the purchase
        if (empty($purchase->invoice_number)) {
            $rules['invoice_number'] = 'required|string|max:255';
        }

        if (empty($purchase->proof_image)) {
            $rules['proof_image'] = 'required|image|max:2048'; // 2MB Max
        }

        $request->validate($rules);

        $request->validate($rules);

        try {
            $updateData = [];

            if ($request->filled('invoice_number')) {
                $updateData['invoice_number'] = $request->invoice_number;
            }

            if ($request->hasFile('proof_image')) {
                $updateData['proof_image'] = $request->file('proof_image')->store('proofs', 'public');
            }

            if (!empty($updateData)) {
                $purchase->update($updateData);
            }

            $this->service->markAsReceived($purchase);

            return back()->with('success', 'Compra recibida y stock actualizado.');

        } catch (PurchaseException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Error al recibir compra: ' . $e->getMessage());
        }
    }

    public function cancel(Purchase $purchase)
    {
        try {
            $this->service->cancelPurchase($purchase);
            return back()->with('success', 'Orden de compra cancelada.');
        } catch (PurchaseException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Error al cancelar compra: ' . $e->getMessage());
        }
    }

    public function markPaid(Purchase $purchase)
    {
        try {
            $this->service->markAsPaid($purchase);
            return back()->with('success', 'Compra marcada como pagada.');
        } catch (PurchaseException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Error al marcar como pagado: ' . $e->getMessage());
        }
    }

    public function restoreToDraft(Purchase $purchase)
    {
        try {
            $this->service->restoreToDraft($purchase);
            return back()->with('success', 'Compra restaurada a borrador.');
        } catch (PurchaseException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Error al restaurar compra: ' . $e->getMessage());
        }
    }
}
