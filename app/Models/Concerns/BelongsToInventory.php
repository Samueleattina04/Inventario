<?php

namespace App\Models\Concerns;

use App\Models\Inventory;
use Illuminate\Database\Eloquent\Builder;

/**
 * Scopes a model to the current inventory (see Inventory::currentId()) and
 * stamps new rows with it. Bulk ::insert() skips model events: add inventory_id there by hand.
 */
trait BelongsToInventory
{
    public static function bootBelongsToInventory(): void
    {
        static::addGlobalScope('inventory', function (Builder $builder) {
            $builder->where($builder->getModel()->qualifyColumn('inventory_id'), Inventory::currentId());
        });

        static::creating(function ($model) {
            if (empty($model->inventory_id)) {
                $model->inventory_id = Inventory::currentId();
            }
        });
    }

    public function inventory()
    {
        return $this->belongsTo(Inventory::class);
    }
}
