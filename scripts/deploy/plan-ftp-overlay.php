<?php
declare(strict_types=1);
// Read-only planning helper. Run directly from Bash with PHP CLI, outside web root.
// No proc_open, filesystem mutations, migrations, or authorization to deploy.
if (PHP_SAPI !== 'cli') exit(64);

require __DIR__.'/runtime-validation.php';

require __DIR__.'/overlay-planning.php';

try {
    $opts = getopt('', ['app-root:', 'stage-root:', 'manifest:', 'manifest-sha256:', 'expected-sha:', 'previous-manifest:', 'bootstrap-review:']);
    foreach (['app-root','stage-root','manifest','manifest-sha256','expected-sha'] as $k)
        if (!isset($opts[$k]) || !is_string($opts[$k])) bad();
    if (!isSha($opts['manifest-sha256']) || !isSha($opts['expected-sha'],40)) bad();
    $policy = jsonFile(__DIR__.'/runtime-policy.json');
    $plan=buildOverlayPlan($opts['app-root'],$opts['stage-root'],$opts['manifest'],$opts['manifest-sha256'],
        $opts['expected-sha'],$policy,$opts['previous-manifest']??null,$opts['bootstrap-review']??null);
    // Private stdout: never post this result or local names to GitHub.
    echo json_encode($plan, JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $e) {
    fwrite(STDERR,"Overlay plan rejected.\n");
    exit(1);
}
