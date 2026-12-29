<?php

[, $live, $line] = $argv;

$handle = fopen($live, 'a');
flock($handle, LOCK_EX);
echo "locked\n";
usleep(400_000);
fwrite($handle, $line."\n");
