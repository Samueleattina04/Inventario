<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Area extends Model
{
    protected $fillable = ['warehouse_id', 'name', 'code', 'sides', 'has_weight_calculator', 'active'];

    /**
     * Sides the operator chooses from (see Position::SIDES), e.g. ['SX', 'CN', 'DX'].
     * Used only when the area has no active positions: otherwise the sides of the chosen position apply.
     */
    public function sideList(): array
    {
        return $this->sides ? explode(',', $this->sides) : [];
    }

    protected function casts(): array
    {
        return [
            'has_weight_calculator' => 'boolean',
            'active'                => 'boolean',
        ];
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function positions()
    {
        return $this->hasMany(Position::class);
    }

    public function activePositions()
    {
        return $this->hasMany(Position::class)->where('active', true);
    }

    public function inventoryRecords()
    {
        return $this->hasMany(InventoryRecord::class);
    }
}
