<?php
/**
 * Trợ lý hướng dẫn — phần nạp MỌI request (general includes, rất nhẹ): khai kênh / chủ đề `huong_dan` để hiện ở
 * Cài đặt ERP → Lark và Ops Notify → 🔔 Thông báo (chọn nhóm Telegram ở đó), và hook cron gửi thông báo phản hồi.
 * Logic ở feedback.php, chỉ nạp khi cron chạy.
 */
if (!defined('ABSPATH')) exit;

child_theme_lark_register_channel('huong_dan', [
    'label'          => 'Trợ lý hướng dẫn — cần bổ sung',
    'description'    => 'Câu nhân viên hỏi trợ lý 🧭 mà chưa có hướng dẫn, hoặc nhân viên báo câu trả lời chưa đúng → quản lý bổ sung HDSD. Có Ops Notify: chuyển chủ đề này sang nhóm Telegram ở 🔔 Thông báo.',
    'default_active' => true,
]);

add_action('thean_sa_feedback_notify', static function ($id): void {
    require_once __DIR__ . '/staff-assistant.php';
    thean_sa_feedback_send((int) $id);
});
