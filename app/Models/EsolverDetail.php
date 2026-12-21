<?php

namespace App\Models;

use App\Models\Concerns\BelongsToInventory;
use Illuminate\Database\Eloquent\Model;

class EsolverDetail extends Model
{
    use BelongsToInventory;

    protected $table    = 'esolver_detail';
    protected $fillable = ['inventory_id', 'mag', 'article_code', 'description', 'lot', 'um', 'quantity'];
}
