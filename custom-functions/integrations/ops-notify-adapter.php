<?php
/**
 * Cách gửi của site cho plugin Ops Notify (tin vận hành định tuyến chủ đề → kênh — repo ivar plans/notification-hub.md
 * N4). GIỐNG HỆT theanmarket ↔ hithean, sửa thì chép sang cả 2.
 *
 *   lark   kênh = các kênh khai bằng child_theme_lark_register_channel() (webhook / chat_id ở Cài đặt ERP → Lark);
 *          gửi bằng child_theme_lark_send_direct() — dùng nguyên payload Lark gốc (raw.lark) nếu có.
 *   Chủ đề: mỗi kênh là một chủ đề cùng tên (khai trong child_theme_lark_register_channel, core/module-loader.php).
 * Mỗi site tự gửi qua Ops Notify của chính nó, không đẩy về hub. Plugin vắng → file không làm gì, Lark gửi như cũ.
 */
if (!defined('ABSPATH') || !function_exists('opsn_transport_register')) return;

opsn_transport_register('lark', [
    'label'    => 'Lark',
    'settings_url' => static fn(): string => admin_url('options-general.php?page=theme-erp-settings&tab=lark'),   // tab Lark (core/lark.php)
    'problem'  => static function (): string {
        child_theme_lark_load();
        foreach (array_keys(child_theme_lark_channel_defs()) as $key) {
            if (child_theme_lark_ready($key)) return '';
        }
        return 'Chưa có kênh Lark nào bật + có webhook (Cài đặt ERP → Lark).';
    },
    'channels' => static function (): array {
        child_theme_lark_load();
        $out = [];
        foreach (child_theme_lark_channel_defs() as $key => $def) {
            $out[$key] = (string) $def['label'] . (child_theme_lark_ready($key) ? '' : ' (tắt / chưa có webhook)');
        }
        return $out;
    },
    'send'     => static function (string $key, array $msg) {
        child_theme_lark_load();
        $payload = $msg['raw']['lark'] ?? ['msg_type' => 'interactive', 'card' => child_theme_lark_build_card([
            'title' => $msg['title'], 'body' => $msg['body'], 'status' => $msg['status'], 'url' => $msg['url'],
            'fields' => $msg['facts'], 'actions' => $msg['actions'],
        ])];
        $GLOBALS['child_theme_lark_in_transport'] = true;
        try {
            $error = child_theme_lark_send_direct($key, (array) $payload);
        } finally {
            $GLOBALS['child_theme_lark_in_transport'] = false;
        }
        return $error === '' ? true : $error;
    },
]);
