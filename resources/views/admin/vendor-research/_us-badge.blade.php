@php
    $badgeClass = ['full' => 'text-bg-success', 'partial' => 'text-bg-warning', 'none' => 'text-bg-danger', 'unknown' => 'text-bg-secondary'][$badge['status']];
@endphp
<span class="badge rounded-pill {{ $badgeClass }}" title="{{ $badge['title'] }}" data-us-badge data-us-status="{{ $badge['status'] }}">{{ $badge['label'] }}</span>
