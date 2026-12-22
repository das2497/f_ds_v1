{{-- A chart's canvas, or a notice when its report failed or has nothing to show. --}}
@if ($failed)
    <div class="d-flex flex-column align-items-center justify-content-center text-center text-muted-slate small" style="height:220px">
        <i class="bi bi-exclamation-triangle text-warning fs-4 mb-1" aria-hidden="true"></i>
        This section couldn't load. Try Refresh.
    </div>
@elseif ($empty)
    <div class="d-flex align-items-center justify-content-center text-muted-slate small" style="height:220px">No data in this period yet.</div>
@else
    <div style="height:220px"><canvas id="{{ $id }}"></canvas></div>
@endif
