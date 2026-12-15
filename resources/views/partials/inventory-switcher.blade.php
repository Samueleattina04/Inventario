{{-- Inventory picker for admin / viewer pages. $dark: light text for dark bars --}}
@php $dark = $dark ?? false; @endphp
@if($currentInventory)
<div class="dropdown">
    <button class="btn btn-sm {{ $dark ? 'btn-outline-light' : 'btn-outline-primary' }} dropdown-toggle text-truncate"
            style="max-width: 260px" type="button" data-bs-toggle="dropdown" aria-expanded="false"
            title="Inventario visualizzato">
        <i class="bi bi-journal-check me-1"></i>{{ $currentInventory->name }}
        @if($currentInventory->active)
            <span class="badge bg-success ms-1">In corso</span>
        @else
            <span class="badge bg-secondary ms-1">Chiuso</span>
        @endif
    </button>
    <ul class="dropdown-menu dropdown-menu-end shadow" style="min-width: 260px">
        <li><h6 class="dropdown-header">Inventario da visualizzare</h6></li>
        @foreach($allInventories as $inv)
        <li>
            <form method="POST" action="{{ route('inventories.view', $inv) }}" class="m-0">
                @csrf
                <button type="submit" class="dropdown-item d-flex justify-content-between align-items-center gap-2 {{ $inv->id === $currentInventory->id ? 'active' : '' }}">
                    <span class="text-truncate">{{ $inv->name }}</span>
                    @if($inv->active)
                        <span class="badge bg-success">In corso</span>
                    @else
                        <span class="badge bg-secondary">Chiuso</span>
                    @endif
                </button>
            </form>
        </li>
        @endforeach
        @if(auth()->user()?->isAdmin() && request()->routeIs('admin.*'))
        <li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item" href="{{ route('admin.dashboard') }}#inventari"><i class="bi bi-gear me-1"></i>Gestisci inventari</a></li>
        @endif
    </ul>
</div>
@endif
