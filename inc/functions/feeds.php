<?php 
/**
 * Direct cURL fallback for fetching RSS feeds (forces IPv4, HTTP/1.1, compression, browser headers).
 */
function i8_fetch_feed_with_curl($url, &$error_out = '')
{
    if (!function_exists('curl_init')) {
        $error_out = 'اکستنشن cURL در سرور فعال نیست.';
        return false;
    }

    $parsed = parse_url($url);
    $host   = isset($parsed['host']) ? $parsed['host'] : '';
    $scheme = isset($parsed['scheme']) ? $parsed['scheme'] : 'https';
    $referer = $host ? ($scheme . '://' . $host . '/') : '';

    $headers = array(
        'Accept: application/rss+xml, application/xml, text/xml, text/html, */*;q=0.8',
        'Accept-Language: fa-IR,fa;q=0.9,en-US;q=0.8,en;q=0.7',
        'Cache-Control: no-cache',
        'Connection: keep-alive',
    );
    if ($referer) {
        $headers[] = 'Referer: ' . $referer;
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
    curl_setopt($ch, CURLOPT_ENCODING, '');
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36');
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $body = curl_exec($ch);
    $curl_errno = curl_errno($ch);
    $curl_error = curl_error($ch);
    $http_code  = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    curl_close($ch);

    if ($body === false || $curl_errno !== 0) {
        $error_out = 'cURL error ' . $curl_errno . ': ' . $curl_error;
        if ($curl_errno === 28) {
            $error_out .= ' (احتمال مسدود بودن آی‌پی سرور شما در فایروال سایت مقصد یا کندی شدید پاسخ‌گویی)';
        }
        return false;
    }

    if ($http_code !== 200) {
        $error_out = 'کد وضعیت HTTP (cURL): ' . $http_code;
        return false;
    }

    return $body;
}

// Function to fetch the RSS feed
function fetch_rss_feed($url)
{
    global $i8_last_feed_error;
    $i8_last_feed_error = '';

    // Make sure URL is properly encoded if it contains Persian or non-ASCII characters
    $encoded_url = $url;
    if (function_exists('encodeUrl')) {
        $encoded_url = encodeUrl(trim($url));
    } elseif (function_exists('encode_persian_chracter_allowed_url')) {
        $encoded_url = encode_persian_chracter_allowed_url(trim($url));
    } else {
        $encoded_url = preg_replace_callback('/[^\x20-\x7f]/', function ($matches) {
            return rawurlencode($matches[0]);
        }, trim($url));
    }

    $args = array(
        'timeout'     => 25,
        'sslverify'   => false,
        'httpversion' => '1.1',
        'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        'headers'     => array(
            'Accept'          => 'application/rss+xml, application/xml, text/xml, text/html, */*;q=0.8',
            'Accept-Language' => 'fa-IR,fa;q=0.9,en-US;q=0.8,en;q=0.7',
        ),
    );

    $response = wp_remote_get($encoded_url, $args);
    $body = '';
    $wp_err_msg = '';

    if (is_wp_error($response)) {
        $wp_err_msg = $response->get_error_message();
        error_log('i8 fetch_rss_feed wp_remote_get error: ' . $wp_err_msg . ' for URL: ' . $url);
    } else {
        $response_code = wp_remote_retrieve_response_code($response);
        if ($response_code === 200) {
            $body = wp_remote_retrieve_body($response);
        } else {
            $wp_err_msg = 'کد وضعیت HTTP: ' . $response_code;
            error_log('i8 fetch_rss_feed HTTP error code: ' . $response_code . ' for URL: ' . $url);
        }
    }

    // Fallback to direct cURL (with IPv4 & HTTP/1.1) if wp_remote_get failed or returned empty
    if (empty($body)) {
        $curl_err = '';
        $curl_body = i8_fetch_feed_with_curl($encoded_url, $curl_err);
        if (!empty($curl_body)) {
            $body = $curl_body;
        } else {
            $i8_last_feed_error = !empty($curl_err) ? $curl_err : ($wp_err_msg ?: 'پاسخ دریافتی از سرور خالی بود.');
            return false;
        }
    }

    // Strip UTF-8 BOM and leading/trailing whitespace before XML parsing
    $body = preg_replace('/^\xEF\xBB\xBF/', '', ltrim($body));
    if (empty($body)) {
        $i8_last_feed_error = 'پاسخ دریافتی از سرور خالی بود.';
        return false;
    }

    // Suppress errors and capture them manually
    libxml_use_internal_errors(true);
    $rss_feed = simplexml_load_string($body);

    if ($rss_feed === false) {
        $errors = libxml_get_errors();
        $xml_err_msgs = [];
        foreach ($errors as $error) {
            $xml_err_msgs[] = trim($error->message);
        }
        libxml_clear_errors();
        libxml_use_internal_errors(false);

        $i8_last_feed_error = 'خطا در پارس XML فید: ' . implode(' | ', array_slice($xml_err_msgs, 0, 3));
        error_log('i8 fetch_rss_feed XML error: ' . $i8_last_feed_error . ' for URL: ' . $url);
        return false;
    }
    libxml_use_internal_errors(false);
    return $rss_feed;
}

// Function to check if an item already exists in the database
function custom_rss_parser_item_exists($guid)
{
    global $wpdb;
    $table_name = $wpdb->prefix . 'custom_rss_items';

    $result = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table_name WHERE guid = %s", $guid . ''));

    return $result > 0;
}

// Function to insert a new item into the custom table
function custom_rss_parser_insert_item($title, $pub_date, $guid, $resource_id, $resource_name)
{
    global $wpdb;
    $table_name = $wpdb->prefix . 'custom_rss_items';

    $wpdb->insert(
        $table_name,
        array(
            'title' => '' . $title,
            'resource_name' => $resource_name,
            'resource_id' => $resource_id,
            'pub_date' => $pub_date,
            'guid' => '' . $guid,
        )
    );
}


add_action('remove_all_feed_on_feeds_table', 'remove_all_feed_on_feeds_table');


// remove all feed on feed table [custom_rss_items]
function remove_all_feed_on_feeds_table()
{
    global $wpdb;
    $table_name = $wpdb->prefix . 'custom_rss_items';
    $delete_status = $wpdb->query("DELETE FROM $table_name");
    if ($delete_status) {
        wp_safe_redirect(add_query_arg('success', 'true', wp_get_referer()));
        exit;
    } else {
        echo '<div class="notice notice-error is-dismissible">
                <p>مشکلی پیش آمد!</p>
            </div>';
    }
}