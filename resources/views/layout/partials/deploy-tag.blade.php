@php
    $releaseTag = \App\Support\DeploymentStatus::publishedTag(config('deployment-status.private_root'), base_path());
@endphp
@if ($releaseTag !== null)
    <div class="{{ $releaseClass ?? 'small mt-1' }}" data-deploy-tag="{{ $releaseTag }}">Release: {{ $releaseTag }}</div>
@endif
