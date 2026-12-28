@php
    $releaseTag = \App\Support\ReleaseLabel::current();
@endphp
@if ($releaseTag !== null)
    <div class="{{ $releaseClass ?? 'small mt-1' }}" data-deploy-tag="{{ $releaseTag }}">Release: {{ $releaseTag }}</div>
@endif
