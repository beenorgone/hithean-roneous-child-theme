<?php
/** Regression: incomplete migrations must not mark schema ready or bypass the required unique index. */
foreach(['complete','missing_column','missing_unique','busy'] as $case){
    passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/fixtures/stock-notify-schema.php').' '.escapeshellarg($case),$code);
    if($code!==0)exit($code);
}
