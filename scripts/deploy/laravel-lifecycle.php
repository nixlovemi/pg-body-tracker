<?php
declare(strict_types=1);

// Fixed Laravel 8 CLI contract. Controller must start each command in a fresh
// PHP process (direct shell invocation, not PHP proc_open), with reviewed app
// root, production env, and the locks held. This function is used for isolated
// tests of the in-process Laravel console interface; no general command input.
function lifecycleArtisanArguments(string $step): array {
    return match ($step) {
        'migrate'=>['migrate',['--force'=>true]],
        'config-clear'=>['config:clear',[]],
        'route-clear'=>['route:clear',[]],
        'view-clear'=>['view:clear',[]],
        default=>throw new RuntimeException('unsupported lifecycle step'),
    };
}
function lifecycleArtisan(string $step,callable $invoke): void {
    [$name,$arguments]=lifecycleArtisanArguments($step);
    if ($invoke($name,$arguments)!==0) throw new RuntimeException('Laravel lifecycle command failed');
}
