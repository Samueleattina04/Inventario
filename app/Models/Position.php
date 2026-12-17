<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A shelf, row, pallet… inside an area */
class Position extends Model
{
    protected $fillable = ['area_id', 'name', 'code', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** Next free numeric code in an area: 001, 002, … */
    public static function nextCode(int $areaId): string
    {
        $max = static::where('area_id', $areaId)->pluck('code')
            ->filter(fn($c) => ctype_digit((string) $c))
            ->map(fn($c) => (int) $c)
            ->max() ?? 0;
        return str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    public function area()
    {
        return $this->belongsTo(Area::class);
    }

    public function inventoryRecords()
    {
        return $this->hasMany(InventoryRecord::class);
    }
}
