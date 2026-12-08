<?php
/**
 * Lark qua Ops Notify (core/lark.php + integrations/ops-notify-adapter.php — giống hệt hithean ↔ theanmarket):
 * có plugin thì child_theme_lark_* gửi theo chủ đề cùng tên, payload gốc đi kèm; cách gửi lark gửi thẳng, không vòng lặp.
 * Không cần WordPress / mạng / plugin thật (stub opsn_*).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ABSPATH', __DIR__);
$GLOBALS['options'] = []; $GLOBALS['sent'] = [];
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function update_option($k, $v, ...$a) { $GLOBALS['options'][$k] = $v; return true; }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function is_wp_error($v) { return false; }
function wp_remote_post($url, $args) { $GLOBALS['sent'][] = ['url' => $url, 'body' => json_decode($args['body'], true)]; return ['http' => 200]; }
function wp_remote_retrieve_response_code($r) { return 200; }
function wp_remote_retrieve_body($r) { return '{"code":0}'; }
function child_theme_lark_load(): bool { return true; }
// Stub plugin Ops Notify: chủ đề → kênh theo $GLOBALS['routes'], gọi cách gửi đã khai.
$GLOBALS['topics'] = []; $GLOBALS['transports'] = []; $GLOBALS['routes'] = [];
function opsn_topic_register($k, $t) { $GLOBALS['topics'][$k] = $t; }
function opsn_transport_register($k, $t) { $GLOBALS['transports'][$k] = $t; }
function opsn_send($topic, $msg) {
    $GLOBALS['opsn'][] = [$topic, $msg];
    if (!isset($GLOBALS['topics'][$topic])) return ['ok' => false, 'sent' => 0, 'errors' => ['Chủ đề chưa khai']];
    $sent = 0; $errors = [];
    foreach ($GLOBALS['routes'][$topic] ?? $GLOBALS['topics'][$topic]['channels'] as $ch) {
        [$tk, $ck] = explode(':', $ch, 2);
        $r = call_user_func($GLOBALS['transports'][$tk]['send'], $ck, $msg + ['status' => 'info', 'url' => '', 'facts' => [], 'actions' => []]);
        $r === true ? $sent++ : $errors[] = $ch . ': ' . $r;
    }
    return ['ok' => $sent > 0 && !$errors, 'sent' => $sent, 'errors' => $errors];
}
function child_theme_lark_register_channel(string $key, array $def): void {
    $GLOBALS['child_theme_lark_channel_defs'][$key] = $def + ['label' => $key, 'description' => '', 'fallback' => '', 'default_active' => false];
    opsn_topic_register($key, ['label' => $def['label'], 'channels' => ['lark:' . $key]]);
}
require dirname(__DIR__) . '/custom-functions/core/lark.php';
require dirname(__DIR__) . '/custom-functions/integrations/ops-notify-adapter.php';

$count = 0;
function check($c, $m) { global $count; $count++; if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
$hook = static fn(string $t) => 'https://open.larksuite.com/open-apis/bot/v2/hook/' . $t;
$GLOBALS['options']['child_theme_lark_migrated'] = 99;
child_theme_lark_register_channel('kho', ['label' => 'Xuất kho']);
child_theme_lark_register_channel('uu_dai', ['label' => 'Ưu đãi']);
child_theme_lark_save_channel(['key' => 'kho', 'label' => 'Xuất kho', 'type' => 'webhook', 'value' => $hook('kho'), 'active' => true]);
child_theme_lark_save_channel(['key' => 'uu_dai', 'label' => 'Ưu đãi', 'type' => 'webhook', 'value' => $hook('uudai'), 'active' => true]);

// Tin chuẩn từ payload Lark.
$m = child_theme_lark_payload_message('kho', ['msg_type' => 'text', 'content' => ['text' => "Phiếu XK-1 chờ duyệt\nKho A: 3 dòng"]]);
check($m['title'] === 'Phiếu XK-1 chờ duyệt' && $m['body'] === 'Kho A: 3 dòng' && $m['raw']['lark']['msg_type'] === 'text', 'Tin chữ → title dòng đầu + raw gốc');
$m = child_theme_lark_payload_message('kho', ['msg_type' => 'interactive', 'card' => child_theme_lark_build_card(['title' => 'HSD', 'body' => 'Lô 12', 'fields' => [['label' => 'SL', 'value' => '5']]])]);
check($m['title'] === 'HSD' && str_contains($m['body'], 'Lô 12') && str_contains($m['body'], 'SL'), 'Thẻ → title header + body từ phần tử');

// Có plugin: đi qua chủ đề, Lark nhận đúng payload gốc (vẫn là tin chữ), không vòng lặp.
check(child_theme_lark_text('kho', "Xin chào\ndòng 2") === '', 'Gửi qua chủ đề thành công');
check(($GLOBALS['opsn'][0][0] ?? '') === 'kho' && count($GLOBALS['opsn']) === 1, 'Đúng chủ đề cùng tên, gọi opsn_send 1 lần');
check(count($GLOBALS['sent']) === 1 && $GLOBALS['sent'][0]['url'] === $hook('kho') && $GLOBALS['sent'][0]['body']['msg_type'] === 'text', 'Lark nhận nguyên tin chữ vào nhóm kho');
check(empty($GLOBALS['child_theme_lark_in_transport']), 'Cờ đang-gửi được trả lại');

// Admin đổi chỉ định: tin kho sang nhóm ưu đãi.
$GLOBALS['sent'] = []; $GLOBALS['routes']['kho'] = ['lark:uu_dai'];
child_theme_lark_notify('kho', ['title' => 'T']);
check(count($GLOBALS['sent']) === 1 && $GLOBALS['sent'][0]['url'] === $hook('uudai'), 'Chỉ định ở Ops Notify thắng');

// Kênh đích tắt → lỗi trả về cho tính năng.
$GLOBALS['routes']['kho'] = ['lark:kho'];
child_theme_lark_save_channel(['key' => 'kho', 'active' => false]);
check(str_contains(child_theme_lark_text('kho', 'x'), 'đang tắt'), 'Kênh đích tắt → lỗi');
// Admin tắt hẳn chủ đề → không lỗi.
$GLOBALS['routes']['kho'] = [];
check(child_theme_lark_text('kho', 'x') !== '', 'Chủ đề không còn kênh → lỗi (stub không có cờ tắt)');

// Danh sách kênh cho màn Ops Notify + gửi thẳng không qua chủ đề.
$ch = call_user_func($GLOBALS['transports']['lark']['channels']);
check(isset($ch['kho'], $ch['uu_dai']) && str_contains($ch['kho'], 'tắt'), 'Kênh liệt kê đủ, đánh dấu kênh tắt');
$GLOBALS['opsn'] = []; $GLOBALS['sent'] = [];
check(child_theme_lark_send_direct('uu_dai', ['msg_type' => 'text', 'content' => ['text' => 'thử']]) === '' && !$GLOBALS['opsn'], 'Gửi thẳng không qua định tuyến');

echo "PASS: {$count} assertions\n";
