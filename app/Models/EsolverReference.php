<?php

namespace App\Models;

use App\Models\Concerns\BelongsToInventory;
use Illuminate\Database\Eloquent\Model;

class EsolverReference extends Model
{
    use BelongsToInventory;

    protected $table    = 'esolver_reference';
    protected $fillable = ['inventory_id', 'article_code', 'description', 'um', 'quantity', 'external_qty'];
}
