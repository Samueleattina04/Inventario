<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A shelf, row, pallet… inside an area */
class Position extends Model
{
    protected $fillable = ['area_id', 'name', 'code', 'sides', 'active'];

    /** Sides a position can have, in display order */
    public const SIDES = ['SX' => 'Sinistra', 'CN' => 'Centrale', 'DX' => 'Destra'];

    /** Normalize a list of sides ("dx, sx", ['SX','CN']…) to "SX,CN,DX"; null when none */
    public static function normalizeSides(string|array|null $value): ?string
    {
        $items = is_array($value) ? $value : preg_split('/[\s,;\/]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
        $items = array_map(fn($s) => match ($s = strtoupper(trim((string) $s))) {
            'C', 'CENTRO', 'CENTRALE' => 'CN', 'S', 'SINISTRA' => 'SX', 'D', 'DESTRA' => 'DX', default => $s,
        }, $items);
        $list = array_values(array_filter(array_keys(self::SIDES), fn($s) => in_array($s, $items, true)));
        return $list ? implode(',', $list) : null;
    }

    /** Values of a list that are not valid sides */
    public static function invalidSides(string $value): array
    {
        $items = preg_split('/[\s,;\/]+/', strtoupper($value), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter($items, fn($s) => ! in_array($s, ['SX', 'CN', 'DX', 'C', 'S', 'D', 'CENTRO', 'CENTRALE', 'SINISTRA', 'DESTRA'], true)));
    }

    /** @return string[] e.g. ['SX', 'CN', 'DX'] */
    public function sideList(): array
    {
        return $this->sides ? explode(',', $this->sides) : [];
    }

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
