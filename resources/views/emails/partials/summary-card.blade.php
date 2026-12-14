@php
    $items = $items ?? [];
    $count = $count ?? count($items);
    $tone = $tone ?? 'neutral';
    $limit = $limit ?? 6;
    $showCount = $showCount ?? false;
@endphp
<div class="summary-card is-{{ $tone }}">
    <table role="presentation" class="summary-heading" cellpadding="0" cellspacing="0">
        <tr>
            <td><p class="summary-title"><span class="summary-dot">●</span>{{ $title }}</p></td>
            @if(!empty($badge))
                <td class="summary-badge-cell"><span class="summary-badge">{{ $badge }}</span></td>
            @endif
        </tr>
    </table>
    <div class="summary-detail">
        @if($showCount)
            <p class="summary-count">{{ $count }} <span class="summary-label">รายการ</span></p>
        @endif
        @if(!empty($detailLabel))
            <p class="summary-label">{{ $detailLabel }}</p>
            <p class="summary-value">{{ $description }}</p>
        @else
            <p class="summary-description">{{ $description }}</p>
        @endif
    </div>
    @if(!empty($items) && !empty($formatter))
        <div class="summary-list">
            @foreach(array_slice($items, 0, $limit) as $item)
                <p>{{ $formatter($item) }}</p>
            @endforeach
            @if(count($items) > $limit)
                <p class="muted-note">และอีก {{ count($items) - $limit }} รายการ</p>
            @endif
        </div>
    @endif
</div>
