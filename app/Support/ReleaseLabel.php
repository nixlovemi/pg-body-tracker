<?php

namespace App\Support;

/**
 * Presentation-only release label. Manual configuration never confirms a
 * deployment or changes the private receipt, ledger, or status endpoint.
 */
final class ReleaseLabel
{
    public static function current(): ?string
    {
        $source = config('deployment-status.display_source', 'confirmed');

        if ($source === 'confirmed') {
            return DeploymentStatus::publishedTag(config('deployment-status.private_root'), base_path());
        }

        if ($source !== 'manual') {
            return null;
        }

        $tag = config('deployment-status.manual_tag');

        if (!is_string($tag) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/D', $tag)
            || str_contains($tag, '..') || str_ends_with($tag, '.lock')) {
            return null;
        }

        return $tag;
    }
}
