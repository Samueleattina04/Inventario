<?php

namespace App\Models;

use App\Models\Concerns\BelongsToInventory;
use Illuminate\Database\Eloquent\Model;

class InventoryRecord extends Model
{
    use BelongsToInventory;

    protected $fillable = [
        'inventory_id', 'user_id', 'warehouse_id', 'area_id', 'position_id', 'side',
        'article_code', 'esolver_article_code', 'description', 'um', 'lot', 'esolver_lot', 'expiry_date',
        'quantity', 'db_source',
        'sample_count', 'sample_weight', 'total_weight', 'tare',
        'notes', 'hidden', 'rettified', 'client_uuid', 'saved_offline',
    ];

    protected function casts(): array
    {
        return [
            'quantity'      => 'decimal:4',
            'sample_weight' => 'decimal:4',
            'total_weight'  => 'decimal:4',
            'tare'          => 'decimal:4',
            'expiry_date'   => 'date',
            'saved_offline' => 'boolean',
        ];
    }

    /** True when the unit of measure counts pieces (see config inventory.piece_ums) */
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

    public function user()
    {
        // Also deleted users: their records keep the name
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function area()
    {
        return $this->belongsTo(Area::class);
    }

    public function position()
    {
        return $this->belongsTo(Position::class);
    }

    /** Area name, followed by the position and its side when there are (e.g. "Fondo Capannone › 1-A › DX") */
    public function getAreaLabelAttribute(): string
    {
        $area = $this->area?->name ?? '';
        $position = $this->position?->name;
        if (! $position) {
            return $area;
        }
        if ($this->side) {
            $position .= ' › ' . $this->side;
        }
        return $area !== '' ? $area . ' › ' . $position : $position;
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
