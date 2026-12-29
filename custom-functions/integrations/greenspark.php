<?php
/**
 * Widget Greenspark: giữ sẵn HTML, khách không chờ API.
 *
 * Trước đây mỗi lượt mở trang sản phẩm gọi thẳng api.getgreenspark.com (~0,9 giây, chờ tối đa 30 giây khi bên đó chậm)
 * và in cả lỗi cURL ra trang. Nay: có bản giữ → trả ngay; quá 12 giờ → vẫn trả bản cũ, cron lấy bản mới.
 * API lỗi → giữ bản cũ, 10 phút sau mới thử lại. Khóa: HITHEAN_GREENSPARK_API_KEY (chưa khai → không hiện).
 */
if (!defined('ABSPATH')) {
    exit;
}

const HITHEAN_GREENSPARK_REFRESH = 'hithean_greenspark_refresh';

/** Các widget đang dùng: đường dẫn API + nội dung gửi. */
function hithean_greenspark_widgets(): array
{
    return [
        'by-percentage-of-revenue-widget' => [
            'integrationSlug' => 'ivar-viet-nam-trading-and-service-company-limited-96506',
            'color'           => 'green',
            'withPopup'       => false,
            'style'           => 'default',
            'popupTheme'      => 'light',
        ],
        'full-width-banner' => [
            'options' => ['trees', 'monthsEarthPositive', 'carbon', 'footballPitches'],
        ],
    ];
}

/** Gọi API và cất kết quả. Trả HTML mới, '' nếu lỗi (bản cũ giữ nguyên). */
function hithean_greenspark_fetch(string $widget, int $timeout = 15): string
{
    $widgets = hithean_greenspark_widgets();
    $key     = defined('HITHEAN_GREENSPARK_API_KEY') ? (string) HITHEAN_GREENSPARK_API_KEY : '';
    $pause   = 'hithean_greenspark_pause_' . $widget;
    if ($key === '' || !isset($widgets[$widget]) || get_transient($pause)) {
        return '';
    }
    set_transient($pause, 1, 10 * MINUTE_IN_SECONDS); // gỡ khi thành công
    $response = wp_remote_post('https://api.getgreenspark.com/v2/widgets/' . $widget . '?lng=en', [
        'timeout' => $timeout,
        'headers' => ['accept' => 'application/json', 'content-type' => 'application/json', 'x-api-key' => $key],
        'body'    => wp_json_encode($widgets[$widget]),
    ]);
    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $html = $code >= 200 && $code < 300 ? trim((string) wp_remote_retrieve_body($response)) : '';
    if ($html === '' || strpos($html, '<') === false || strlen($html) > 300000) {
        error_log('[hithean greenspark] ' . $widget . ': ' . (is_wp_error($response) ? $response->get_error_code() : 'HTTP ' . $code) . ', giữ bản cũ');
        return '';
    }
    update_option('hithean_greenspark_' . $widget, ['html' => $html, 'time' => time()], false);
    delete_transient($pause);
    return $html;
}

/** HTML của widget. Chỉ lần đầu tiên (chưa có bản nào) mới gọi API ngay, chờ tối đa 4 giây. */
function hithean_greenspark_html(string $widget): string
{
    if (!defined('HITHEAN_GREENSPARK_API_KEY') || (string) HITHEAN_GREENSPARK_API_KEY === '') {
        return '';
    }
    $saved = get_option('hithean_greenspark_' . $widget);
    if (!is_array($saved) || empty($saved['html'])) {
        return hithean_greenspark_fetch($widget, 4);
    }
    if (time() - (int) ($saved['time'] ?? 0) > 12 * HOUR_IN_SECONDS && !wp_next_scheduled(HITHEAN_GREENSPARK_REFRESH, [$widget])) {
        wp_schedule_single_event(time(), HITHEAN_GREENSPARK_REFRESH, [$widget]);
    }
    return (string) $saved['html'];
}
add_action(HITHEAN_GREENSPARK_REFRESH, 'hithean_greenspark_fetch', 10, 1);
