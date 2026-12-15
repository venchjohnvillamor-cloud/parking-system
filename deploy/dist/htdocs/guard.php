<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_role('attendant');
redirect('attendant.php');
