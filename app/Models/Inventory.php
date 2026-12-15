<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * An inventory session. Only one is active: operators always record into it.
 * Admin, backoffice and viewer pages show the inventory chosen in the session (default: the active one).
 */
class Inventory extends Model
{
    public const SESSION_KEY = 'viewed_inventory_id';

    protected $fillable = ['name', 'active', 'started_at', 'closed_at'];

    protected function casts(): array
    {
        return [
            'active'     => 'boolean',
            'started_at' => 'datetime',
            'closed_at'  => 'datetime',
        ];
    }

    public function records()
    {
        return $this->hasMany(InventoryRecord::class)->withoutGlobalScope('inventory');
    }

    public static function active(): ?self
    {
        return static::where('active', true)->orderByDesc('id')->first();
    }

    public static function activeId(): ?int
    {
        return static::where('active', true)->orderByDesc('id')->value('id');
    }

    /**
     * Inventory the current request works on:
     *  - admin.* and viewer.* pages → the one chosen in the session, else the active one
     *  - everything else (scan, save, history, console) → the active one
     */
    public static function currentId(): ?int
    {
        $request = app()->bound('request') ? app('request') : null;
        $route   = $request?->route();

        if (! $route) {
            return static::activeId();
        }
        if ($request->attributes->has('inventory_id')) {
            return $request->attributes->get('inventory_id');
        }

        $id = static::resolveForRequest($request, (string) $route->getName());
        $request->attributes->set('inventory_id', $id);
        return $id;
    }

    public static function current(): ?self
    {
        $id = static::currentId();
        return $id ? static::find($id) : null;
    }

    /** Pages that may show an inventory other than the active one */
    public static function isBrowsingRoute(string $routeName): bool
    {
        return str_starts_with($routeName, 'admin.') || str_starts_with($routeName, 'viewer.');
    }

    private static function resolveForRequest(Request $request, string $routeName): ?int
    {
        if (static::isBrowsingRoute($routeName) && $request->hasSession()) {
            $viewed = $request->session()->get(self::SESSION_KEY);
            if ($viewed && static::whereKey($viewed)->exists()) {
                return (int) $viewed;
            }
        }
        return static::activeId();
    }
}
