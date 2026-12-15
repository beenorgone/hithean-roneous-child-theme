<?php
/**
 * Trợ lý hướng dẫn — bảng dữ liệu (một chỗ tạo / nâng mọi bảng của module, chỉ chạy khi dùng tới):
 *  - {prefix}thean_sa_feedback: câu chưa có hướng dẫn / bị báo sai (feedback.php)
 *  - {prefix}thean_sa_answers:  thư viện câu trả lời dùng lại (library.php)
 * Đổi cấu trúc → tăng THEAN_SA_DB_VERSION.
 */
if (!defined('ABSPATH')) exit;

defined('THEAN_SA_DB_VERSION') || define('THEAN_SA_DB_VERSION', '2');

function thean_sa_feedback_table(): string
{
    global $wpdb;
    return $wpdb->prefix . 'thean_sa_feedback';
}

function thean_sa_answers_table(): string
{
    global $wpdb;
    return $wpdb->prefix . 'thean_sa_answers';
}

function thean_sa_db_install(): void
{
    if (get_option('thean_sa_db') === THEAN_SA_DB_VERSION) {
        return;
    }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $charset = $wpdb->get_charset_collate();
    $feedback = thean_sa_feedback_table();
    $answers = thean_sa_answers_table();
    dbDelta("CREATE TABLE {$feedback} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(16) NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'open',
  qhash char(32) NOT NULL,
  role varchar(32) NOT NULL DEFAULT '',
  page varchar(120) NOT NULL DEFAULT '',
  question text NOT NULL,
  answer text NOT NULL,
  source_ids varchar(500) NOT NULL DEFAULT '',
  staff_note text NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  hits int(10) unsigned NOT NULL DEFAULT 1,
  created_at datetime NOT NULL,
  last_at datetime NOT NULL,
  notified_at datetime NULL DEFAULT NULL,
  notify_error varchar(255) NOT NULL DEFAULT '',
  resolved_by bigint(20) unsigned NOT NULL DEFAULT 0,
  resolved_at datetime NULL DEFAULT NULL,
  resolution text NOT NULL,
  PRIMARY KEY  (id),
  KEY status_created (status,created_at),
  KEY qhash (qhash)
) {$charset};");
    dbDelta("CREATE TABLE {$answers} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  qhash char(32) NOT NULL,
  role varchar(32) NOT NULL DEFAULT '',
  question text NOT NULL,
  answer text NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'draft',
  origin varchar(16) NOT NULL DEFAULT 'ai',
  feedback_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  uses int(10) unsigned NOT NULL DEFAULT 0,
  last_used_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY qhash (qhash),
  KEY status (status)
) {$charset};");
    foreach ([$feedback, $answers] as $table) {
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            error_log('[staff-assistant] không tạo được bảng ' . $table . ': ' . $wpdb->last_error);
            return; // không ghi version → lần sau thử lại
        }
    }
    update_option('thean_sa_db', THEAN_SA_DB_VERSION, true);
}
