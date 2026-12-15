{{-- Warning when the page shows an inventory other than the active one --}}
@if($currentInventory && ! $currentInventory->active)
<div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 py-2">
    <div>
        <i class="bi bi-archive-fill me-2"></i>
        Stai visualizzando l'inventario chiuso <strong>{{ $currentInventory->name }}</strong>.
        @if($activeInventory)
            Gli operatori registrano in <strong>{{ $activeInventory->name }}</strong>.
        @endif
    </div>
    @if($activeInventory)
    <form method="POST" action="{{ route('inventories.view', $activeInventory) }}" class="m-0">
        @csrf
        <button type="submit" class="btn btn-sm btn-warning">
            <i class="bi bi-arrow-return-left me-1"></i>Torna all'inventario in corso
        </button>
    </form>
    @endif
</div>
@endif
