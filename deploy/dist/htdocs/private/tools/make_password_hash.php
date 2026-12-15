<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php tools/make_password_hash.php <password>\n");
    exit(2);
}

$hash = password_hash($argv[1], PASSWORD_DEFAULT);
if (!is_string($hash)) {
    fwrite(STDERR, "Unable to generate a password hash.\n");
    exit(1);
}

fwrite(STDOUT, $hash . PHP_EOL);
