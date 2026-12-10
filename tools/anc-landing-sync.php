<?php
/**
 * Landing An New Chapter — chép lõi dùng chung hithean (bản gốc) → theanmarket. Đích là bản chép, không sửa tay.
 *
 *   custom-functions/shortcodes/{shortcode-anc-product-cards.php, shortcode-wc-product-field.php}
 *   pages/an-new-chapter/{an-new-chapter.css, an-new-chapter.js}
 *   templates/template-landing-page.php
 *   tests/{anc-product-cards.php, anc-landing-ui.cjs, fixtures/anc-wp-stubs.php}
 *
 * Phần riêng từng site (enqueue, loader, chữ trạng thái kho, trang HTML) KHÔNG chép.
 *
 * Chạy:  php tools/anc-landing-sync.php           chép
 *        php tools/anc-landing-sync.php --check   chỉ kiểm, lệch → exit 1 (test theanmarket tests/anc-landing-sync.php cũng kiểm)
 *
 * Plan: theanmarket plans/landing-sunwarrior-yeast-hero.md §5.
 */

$check = in_array('--check', $argv, true);
$src_root = dirname(__DIR__);
$dst_root = dirname($src_root) . '/theanmarket-wr-nitro-child-theme';
if (!is_dir($dst_root)) {
    fwrite(STDERR, "✗ không thấy {$dst_root}\n");
    exit(1);
}

$files = [
    'custom-functions/shortcodes/shortcode-anc-product-cards.php',
    'custom-functions/shortcodes/shortcode-wc-product-field.php',
    'pages/an-new-chapter/an-new-chapter.css',
    'pages/an-new-chapter/an-new-chapter.js',
    'templates/template-landing-page.php',
    'tests/anc-product-cards.php',
    'tests/anc-landing-ui.cjs',
    'tests/fixtures/anc-wp-stubs.php',
];

$drift = 0;
foreach ($files as $rel) {
    $src = $src_root . '/' . $rel;
    $dst = $dst_root . '/' . $rel;
    if (!is_file($src)) {
        fwrite(STDERR, "✗ thiếu nguồn {$rel}\n");
        $drift++;
        continue;
    }
    $body = (string) file_get_contents($src);
    if (is_file($dst) && (string) file_get_contents($dst) === $body) {
        continue;
    }
    $drift++;
    if ($check) {
        echo "✗ lệch: {$rel}\n";
        continue;
    }
    if (!is_dir(dirname($dst)) && !mkdir(dirname($dst), 0775, true)) {
        fwrite(STDERR, "✗ không tạo được thư mục cho {$rel}\n");
        exit(1);
    }
    file_put_contents($dst, $body);
    echo "  ghi  theanmarket/{$rel}\n";
}

if ($check) {
    echo $drift ? "Lệch {$drift} file — chạy ở hithean: php tools/anc-landing-sync.php\n" : "OK — lõi landing khớp hithean ↔ theanmarket.\n";
    exit($drift ? 1 : 0);
}
echo $drift ? "Đã chép {$drift} file.\n" : "Không có gì đổi.\n";
