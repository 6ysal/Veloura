<?php
declare(strict_types=1);

$path = $argv[1] ?? "";
if (!is_string($path) || !str_starts_with($path, "/")) {
    fwrite(STDERR, "A local route path is required.\n");
    exit(2);
}

$_SERVER["REQUEST_URI"] = $path;
register_shutdown_function(static function (): void {
    $status = http_response_code();
    echo "HTTP_STATUS=" . (is_int($status) ? $status : 200) . PHP_EOL;
});

$result = require __DIR__ . "/../router.php";
echo "ROUTER_RETURNED=" . (is_bool($result) ? ($result ? "true" : "false") : "other") . PHP_EOL;
