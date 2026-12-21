<?php

namespace App\Providers;

use App\Models\Inventory;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        // Inventory shown by the page (admin/viewer: the one chosen, operators: the active one)
        View::composer(['layouts.admin', 'layouts.app', 'admin.dashboard', 'viewer.index'], function ($view) {
            $view->with('currentInventory', Inventory::current())
                 ->with('activeInventory', Inventory::active())
                 ->with('allInventories', Inventory::orderByDesc('started_at')->orderByDesc('id')->get());
        });
    }
}
