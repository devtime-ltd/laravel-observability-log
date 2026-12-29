<?php

use DevtimeLtd\LaravelObservabilityLog\Export\Spool;

require __DIR__.'/../../../vendor/autoload.php';

[, $directory, $prefix, $count] = $argv;

$spool = new Spool($directory, 'export');

for ($i = 0; $i < (int) $count; $i++) {
    $spool->append(['{"scopeLogs":[{"logRecords":[{"body":{"stringValue":"'.$prefix.$i.'"}}]}]}'], [1]);
}
