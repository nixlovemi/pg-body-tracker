<?php

declare(strict_types=1);

use App\Console\Commands\DispatchEngagementDigest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script must be executed via CLI.\n";
    exit(1);
}

$projectRoot = dirname(__DIR__);

require $projectRoot . '/vendor/autoload.php';

$app = require $projectRoot . '/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$args = getopt('', [DispatchEngagementDigest::OPTION_USER_ID . '::', 'user-id::', DispatchEngagementDigest::OPTION_DRY_RUN, 'help']);

if (isset($args['help'])) {
    echo "Usage:\n";
    echo "  php scripts/engagement-dispatch.php [--user_id=1|--user-id=1] [--dry-run]\n\n";
    echo "Examples:\n";
    echo "  php scripts/engagement-dispatch.php --user_id=1\n";
    echo "  php scripts/engagement-dispatch.php --user-id=1\n";
    echo "  php scripts/engagement-dispatch.php --dry-run\n";
    exit(0);
}

$options = [];
$userOptions = array_intersect_key($args, array_flip([DispatchEngagementDigest::OPTION_USER_ID, 'user-id']));
if ($userOptions) {
    $userId = reset($userOptions);
    if (count($userOptions) !== 1 || !is_string($userId) || !ctype_digit($userId) || (int) $userId <= 0) {
        fwrite(STDERR, "Provide one positive integer with --user_id or --user-id.\n");
        exit(1);
    }
    $options['--' . DispatchEngagementDigest::OPTION_USER_ID] = (int) $userId;
}
if (isset($args[DispatchEngagementDigest::OPTION_DRY_RUN])) {
    $options['--' . DispatchEngagementDigest::OPTION_DRY_RUN] = true;
}

$exitCode = Artisan::call(DispatchEngagementDigest::COMMAND_NAME, $options);

$response = [
    'message' => 'Engagement dispatch finished.',
    'output' => trim(Artisan::output()),
    'exit_code' => $exitCode,
];

echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;

exit($exitCode);
