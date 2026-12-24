<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Delnavazan\Recorder\Database;

(new Database(dzn_config($argv[1])))->migrate();
