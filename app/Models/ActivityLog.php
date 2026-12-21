<?php

namespace App\Models;

use App\Models\Concerns\BelongsToInventory;
use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    use BelongsToInventory;

    protected $fillable = ['inventory_id', 'user_id', 'action', 'subject_type', 'subject_id', 'old_values', 'new_values', 'description'];

    protected $casts = ['old_values' => 'array', 'new_values' => 'array'];

    public function user()
    {
        // Also deleted users: their records keep the name
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function inventoryRecord()
    {
        return $this->belongsTo(\App\Models\InventoryRecord::class, 'subject_id');
    }

    public function getActionLabelAttribute(): string
    {
        return match ($this->action) {
            'scan_save'    => 'Registrazione inventario',
            'admin_edit'   => 'Modifica registrazione',
            'admin_delete' => 'Eliminazione registrazione',
            'admin_hide'   => 'Registrazione nascosta',
            'admin_unhide' => 'Registrazione ripristinata',
            'rettifica'    => 'Rettifica registrazione',
            'user_delete'  => 'Utente eliminato',
            'user_import'  => 'Utenti importati',
            'quality_check' => 'Controllo lotti Qualità',
            default        => $this->action,
        };
    }
}
