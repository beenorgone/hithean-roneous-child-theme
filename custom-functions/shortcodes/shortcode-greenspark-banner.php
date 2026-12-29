<?php
// SECURITY: Prevent direct file access
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/** AJAX: trả HTML banner đã giữ sẵn (integrations/greenspark.php). */
function get_greenspark_banner() {
    header('Content-Type: text/html; charset=UTF-8');
    echo hithean_greenspark_html('full-width-banner'); // phpcs:ignore WordPress.Security.EscapeOutput -- HTML từ API của Greenspark
    exit;
}

// Register AJAX actions (supports logged-in & guest users)
add_action('wp_ajax_get_greenspark_banner', 'get_greenspark_banner');
add_action('wp_ajax_nopriv_get_greenspark_banner', 'get_greenspark_banner');

/**
 * Register Shortcode for Greenspark Banner
 */
function greenspark_banner_shortcode() {
    ob_start();
    ?>
    <div id="greenspark-banner"></div>

    <script>
    document.addEventListener("DOMContentLoaded", function() {
        fetch("<?php echo admin_url('admin-ajax.php'); ?>", {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: new URLSearchParams({
                action: "get_greenspark_banner"
            })
        })
        .then(response => response.text())  // Expecting raw HTML
        .then(html => {
            document.getElementById("greenspark-banner").innerHTML = html; // Insert HTML into div
        })
        .catch(error => console.error("Error loading Greenspark widget:", error));
    });
    </script>
    <?php
    return ob_get_clean();
}

// Register the shortcode
add_shortcode('greenspark_banner', 'greenspark_banner_shortcode');
