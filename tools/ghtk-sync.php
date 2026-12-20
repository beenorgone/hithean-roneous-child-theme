<?php
/** Đồng bộ runtime/test GHTK từ bản gốc Hithean sang Theanmarket; --check chỉ đối chiếu. */
$root = dirname(__DIR__);
$target = dirname($root) . '/theanmarket-wr-nitro-child-theme';
$check = in_array('--check', $argv, true);
if (!is_dir($target)) throw new RuntimeException('Không tìm thấy checkout Theanmarket.');
foreach (['custom-functions/integrations/ghtk-daily-sync.php', 'tests/ghtk-daily-sync.php', 'tests/ghtk-portal-ui.cjs', 'tests/fixtures/ghtk-portal.php'] as $relative) {
    $source = file_get_contents($root . '/' . $relative);
    if ($check) {
        if (!is_file($target . '/' . $relative) || file_get_contents($target . '/' . $relative) !== $source) throw new RuntimeException('GHTK lệch: ' . $relative);
    } elseif (file_put_contents($target . '/' . $relative, $source) === false) throw new RuntimeException('Không đồng bộ được: ' . $relative);
}
echo "PASS: GHTK runtime/tests synchronized.\n";
