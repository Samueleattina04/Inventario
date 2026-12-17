<?php

namespace App\Models;

use App\Models\Concerns\BelongsToInventory;
use Illuminate\Database\Eloquent\Model;

class InventoryRecord extends Model
{
    use BelongsToInventory;

    protected $fillable = [
        'inventory_id', 'number', 'user_id', 'warehouse_id', 'area_id',
        'article_code', 'esolver_article_code', 'description', 'um', 'lot', 'esolver_lot', 'expiry_date',
        'quantity', 'db_source',
        'sample_count', 'sample_weight', 'total_weight', 'tare',
        'notes', 'hidden', 'rettified',
    ];

    protected function casts(): array
    {
        return [
            'quantity'      => 'decimal:4',
            'sample_weight' => 'decimal:4',
            'total_weight'  => 'decimal:4',
            'tare'          => 'decimal:4',
            'expiry_date'   => 'date',
        ];
    }

    /** True when the unit of measure counts pieces (see config inventory.piece_ums) */
    protected static function booted(): void
    {
        static::creating(function (self $record) {
            if (empty($record->number)) {
                $record->number = static::nextNumber($record->inventory_id ?? Inventory::currentId());
            }
        });
    }

    public static function isPieceUm(?string $um): bool
    {
        $pieces = array_map('strtoupper', config('inventory.piece_ums', []));
        return in_array(strtoupper(trim((string) $um)), $pieces, true);
    }

    /**
     * Quantity to store: a weight-calculator result in pieces is rounded down to a whole number
     * (the small epsilon keeps 99.9999999 from float maths at 100).
     */
    public static function normalizeQuantity(float|string $quantity, ?string $um, bool $fromCalculator): float|string
    {
        if ($fromCalculator && self::isPieceUm($um)) {
            return floor((float) $quantity + 1e-9);
        }
        return $quantity;
    }

    /**
     * Create a record with the next progressive number of its inventory.
     * The inventory row is locked, so two operators saving together never get the same number.
     */
    public static function createNumbered(array $attributes): self
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($attributes) {
            $inventoryId = $attributes['inventory_id'] ?? Inventory::currentId();
            Inventory::whereKey($inventoryId)->lockForUpdate()->first();

            $attributes['inventory_id'] = $inventoryId;
            $attributes['number'] = static::nextNumber($inventoryId);

            return static::create($attributes);
        });
    }

    public static function nextNumber(?int $inventoryId): int
    {
        return (int) static::withoutGlobalScope('inventory')
            ->where('inventory_id', $inventoryId)->max('number') + 1;
    }

    /** Number shown to people: progressive within the inventory (falls back to the id) */
    public function getDisplayNumberAttribute(): int
    {
        return $this->number ?? $this->id;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function area()
    {
        return $this->belongsTo(Area::class);
    }

    public function getDbSourceLabelAttribute(): string
    {
        return match (true) {
            str_starts_with($this->db_source ?? '', 'sqlsrv') => 'SQL Server',
            $this->db_source === 'access'                     => 'Access',
            $this->db_source === 'not_found'                  => 'Non trovato',
            default                                           => $this->db_source ?? '',
        };
    }
}
