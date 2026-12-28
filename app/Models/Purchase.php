<?php

namespace App\Models;

use App\Enums\PurchaseStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class Purchase extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'invoice_number',
        'supplier_id',
        'purchase_date',
        'due_date',
        'total',
        'status',
        'payment_method',
        'notes',
        'proof_image',
        'created_by',
        'taxable_base',
        'iva_amount',
        'wants_invoice',
        'regularization_reason_id',
        'regularization_note',
    ];

    protected $casts = [
        'purchase_date' => 'date',
        'due_date' => 'date',
        'total' => 'integer',
        'supplier_id' => 'integer',
        'created_by' => 'integer',
        'status' => PurchaseStatus::class,
        'taxable_base' => 'integer',
        'iva_amount' => 'integer',
        'wants_invoice' => 'boolean',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function regularizationReason(): BelongsTo
    {
        return $this->belongsTo(RegularizationReason::class);
    }

    public function isRegularized(): bool
    {
        return $this->regularization_reason_id !== null;
    }
}
