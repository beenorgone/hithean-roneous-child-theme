<?php
// HTML của Greenspark, giữ sẵn ở custom-functions/integrations/greenspark.php (không gọi API khi khách mở trang).
if (!defined('ABSPATH')) {
    exit;
}
echo hithean_greenspark_html('by-percentage-of-revenue-widget'); // phpcs:ignore WordPress.Security.EscapeOutput -- HTML từ API của Greenspark
