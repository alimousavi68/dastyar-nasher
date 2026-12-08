<?php 
/**
 * Apply configured proxy settings (HTTP/SOCKS5) to a cURL handle if applicable.
 */
function i8_apply_curl_proxy($ch, $force_proxy = false)
{
    $proxy_url  = trim((string) get_option('i8_fetch_proxy_url', ''));
    $proxy_mode = get_option('i8_fetch_proxy_mode', 'fallback');

    if (empty($proxy_url)) {
        return false;
    }

    if (!$force_proxy && $proxy_mode !== 'always') {
        return false;
    }

    $parts = parse_url($proxy_url);
    if (!$parts || empty($parts['host'])) {
        return false;
    }

    $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : 'http';
    $host   = $parts['host'];
    $port   = isset($parts['port']) ? intval($parts['port']) : 0;

    curl_setopt($ch, CURLOPT_PROXY, $host . ($port ? ':' . $port : ''));

    if ($scheme === 'socks5' || $scheme === 'socks5h') {
        curl_setopt($ch, CURLOPT_PROXYTYPE, ($scheme === 'socks5h' && defined('CURLPROXY_SOCKS5_HOSTNAME')) ? CURLPROXY_SOCKS5_HOSTNAME : CURLPROXY_SOCKS5);
    } elseif ($scheme === 'socks4') {
        curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS4);
    } else {
        curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
    }

    if (!empty($parts['user'])) {
        $auth = $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '');
        curl_setopt($ch, CURLOPT_PROXYUSERPWD, $auth);
    }

    return true;
}

/**
 * Execute a single cURL GET request with optional proxy or HTTP/1.1 tweaks.
 */
function i8_exec_curl_get($url, $use_proxy = false, &$errno_out = 0, &$error_out = '', &$http_code_out = 0)
{
    if (!function_exists('curl_init')) {
        $error_out = 'اکستنشن cURL در سرور فعال نیست.';
        return false;
    }

    $parsed  = parse_url($url);
    $host    = isset($parsed['host']) ? $parsed['host'] : '';
    $scheme  = isset($parsed['scheme']) ? $parsed['scheme'] : 'https';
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
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 12);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
    curl_setopt($ch, CURLOPT_ENCODING, '');
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36');
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    if ($use_proxy) {
        i8_apply_curl_proxy($ch, true);
    }

    $body          = curl_exec($ch);
    $errno_out     = curl_errno($ch);
    $error_out     = curl_error($ch);
    $http_code_out = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    curl_close($ch);

    if ($body === false || $errno_out !== 0 || $http_code_out !== 200) {
        return false;
    }

    return $body;
}

/**
 * Parse configured Relay URLs (one per line or comma-separated) into a clean list.
 */
function i8_get_fetch_relay_urls()
{
    $raw = (string) get_option('i8_fetch_relay_url', '');
    if (trim($raw) === '') {
        return array();
    }

    $lines = preg_split('/[\r\n,]+/', $raw);
    $relays = array();
    foreach ($lines as $line) {
        $line = trim($line);
        if (!empty($line) && preg_match('#^https?://#i', $line)) {
            $relays[] = $line;
        }
    }
    return array_values(array_unique($relays));
}

/**
 * Try fetching a target URL sequentially through configured Relay URLs (failover).
 */
function i8_fetch_via_relays($target_url, &$http_code_out = 0)
{
    $relays = i8_get_fetch_relay_urls();
    if (empty($relays)) {
        return false;
    }

    foreach ($relays as $relay_url) {
        if (strpos($relay_url, '{url}') !== false) {
            $final_relay = str_replace('{url}', rawurlencode($target_url), $relay_url);
        } elseif (preg_match('/[?&]url=$/i', $relay_url)) {
            $final_relay = $relay_url . rawurlencode($target_url);
        } else {
            $final_relay = $relay_url . (strpos($relay_url, '?') !== false ? '&url=' : '?url=') . rawurlencode($target_url);
        }

        $e = 0;
        $err = '';
        $code = 0;
        $body = i8_exec_curl_get($final_relay, false, $e, $err, $code);
        if ($body !== false && !empty($body)) {
            $http_code_out = $code;
            return $body;
        }
    }

    return false;
}

/**
 * Smart multi-stage cURL fetcher:
 * 1. Direct IPv4 (or always-proxy if configured)
 * 2. Fallback to HTTP (port 80) if HTTPS timed out
 * 3. Fallback to configured Proxy (HTTP/SOCKS5)
 * 4. Failover through configured Relay URLs
 */
function i8_fetch_feed_with_curl($url, &$error_out = '')
{
    $proxy_url  = trim((string) get_option('i8_fetch_proxy_url', ''));
    $proxy_mode = get_option('i8_fetch_proxy_mode', 'fallback');

    $errno = 0;
    $err   = '';
    $code  = 0;

    // Stage 1: Direct (or Proxy immediately if mode === 'always')
    $use_proxy_first = (!empty($proxy_url) && $proxy_mode === 'always');
    $body = i8_exec_curl_get($url, $use_proxy_first, $errno, $err, $code);
    if ($body !== false && !empty($body)) {
        return $body;
    }

    // Stage 2: If HTTPS timed out (errno 28), try plain HTTP (port 80)
    if ($errno === 28 && stripos($url, 'https://') === 0) {
        $http_url = 'http://' . substr($url, 8);
        $e2 = 0; $err2 = ''; $c2 = 0;
        $body_http = i8_exec_curl_get($http_url, $use_proxy_first, $e2, $err2, $c2);
        if ($body_http !== false && !empty($body_http)) {
            return $body_http;
        }
    }

    // Stage 3: Fallback to Proxy if configured and not already used
    if (!$use_proxy_first && !empty($proxy_url)) {
        $e3 = 0; $err3 = ''; $c3 = 0;
        $body_proxy = i8_exec_curl_get($url, true, $e3, $err3, $c3);
        if ($body_proxy !== false && !empty($body_proxy)) {
            return $body_proxy;
        }
    }

    // Stage 4: Failover through configured Relay URLs
    $relay_code = 0;
    $body_relay = i8_fetch_via_relays($url, $relay_code);
    if ($body_relay !== false && !empty($body_relay)) {
        return $body_relay;
    }

    if ($errno !== 0) {
        $error_out = 'cURL error ' . $errno . ': ' . $err;
        if ($errno === 28) {
            $error_out .= ' (آی‌پی سرور در فایروال سایت مقصد مسدود است — برای دور زدن این محدودیت می‌توانید در تنظیمات افزونه یک پروکسی ایرانی یا آدرس Relay تنظیم کنید)';
        }
    } else {
        $error_out = 'کد وضعیت HTTP (cURL): ' . $code;
    }

    return false;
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

    $proxy_url  = trim((string) get_option('i8_fetch_proxy_url', ''));
    $proxy_mode = get_option('i8_fetch_proxy_mode', 'fallback');
    $skip_wp_remote = (!empty($proxy_url) && $proxy_mode === 'always');

    $body = '';
    $wp_err_msg = '';

    if (!$skip_wp_remote) {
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

/**
 * AJAX: Test configured or unsaved Proxy and Relay URLs on the spot.
 */
function i8_ajax_test_proxy_relay_handler()
{
    if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'i8_test_network_nonce')) {
        wp_send_json_error(array('message' => 'خطای امنیتی (Nonce نامعتبر است).'), 403);
    }
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => 'شما دسترسی لازم را ندارید.'), 403);
    }

    $proxy_url  = isset($_POST['proxy_url']) ? sanitize_text_field(trim(wp_unslash($_POST['proxy_url']))) : '';
    $raw_relays = isset($_POST['relay_urls']) ? sanitize_textarea_field(wp_unslash($_POST['relay_urls'])) : '';
    $test_url   = isset($_POST['test_url']) ? esc_url_raw(trim(wp_unslash($_POST['test_url']))) : '';
    if (empty($test_url)) {
        $test_url = 'https://www.afkarnews.com/feeds/';
    }

    $results = array();

    // 1. Test Proxy if provided
    if (!empty($proxy_url)) {
        $parts = parse_url($proxy_url);
        if (!$parts || empty($parts['host'])) {
            $results[] = array(
                'label'   => 'پروکسی',
                'ok'      => false,
                'message' => 'فرمت آدرس پروکسی معتبر نیست (مثال: socks5://user:pass@ip:port).',
            );
        } else {
            $t0 = microtime(true);
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $test_url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
            curl_setopt($ch, CURLOPT_ENCODING, '');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36');

            $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : 'http';
            $port   = isset($parts['port']) ? intval($parts['port']) : 0;
            curl_setopt($ch, CURLOPT_PROXY, $parts['host'] . ($port ? ':' . $port : ''));
            if ($scheme === 'socks5' || $scheme === 'socks5h') {
                curl_setopt($ch, CURLOPT_PROXYTYPE, ($scheme === 'socks5h' && defined('CURLPROXY_SOCKS5_HOSTNAME')) ? CURLPROXY_SOCKS5_HOSTNAME : CURLPROXY_SOCKS5);
            } elseif ($scheme === 'socks4') {
                curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS4);
            } else {
                curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
            }
            if (!empty($parts['user'])) {
                curl_setopt($ch, CURLOPT_PROXYUSERPWD, $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : ''));
            }

            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $err   = curl_error($ch);
            $code  = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
            curl_close($ch);
            $ms = round((microtime(true) - $t0) * 1000);

            if ($body !== false && $errno === 0 && $code === 200 && !empty($body)) {
                $results[] = array(
                    'label'   => 'پروکسی (' . $parts['host'] . ')',
                    'ok'      => true,
                    'message' => sprintf('اتصال موفق (HTTP 200، %d میلی‌ثانیه)', $ms),
                );
            } else {
                $msg = $errno ? ('cURL error ' . $errno . ': ' . $err) : ('کد وضعیت HTTP: ' . $code);
                $results[] = array(
                    'label'   => 'پروکسی (' . $parts['host'] . ')',
                    'ok'      => false,
                    'message' => $msg,
                );
            }
        }
    }

    // 2. Test each Relay URL
    $lines = preg_split('/[\r\n,]+/', $raw_relays);
    $relay_idx = 0;
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line)) {
            continue;
        }
        $relay_idx++;
        $host_label = parse_url($line, PHP_URL_HOST) ?: ('#' . $relay_idx);

        if (!preg_match('#^https?://#i', $line)) {
            $results[] = array(
                'label'   => 'رله ' . $relay_idx . ' (' . $host_label . ')',
                'ok'      => false,
                'message' => 'آدرس باید با http:// یا https:// شروع شود.',
            );
            continue;
        }

        if (strpos($line, '{url}') !== false) {
            $final_relay = str_replace('{url}', rawurlencode($test_url), $line);
        } elseif (preg_match('/[?&]url=$/i', $line)) {
            $final_relay = $line . rawurlencode($test_url);
        } else {
            $final_relay = $line . (strpos($line, '?') !== false ? '&url=' : '?url=') . rawurlencode($test_url);
        }

        $t0 = microtime(true);
        $e = 0;
        $err = '';
        $code = 0;
        $body = i8_exec_curl_get($final_relay, false, $e, $err, $code);
        $ms = round((microtime(true) - $t0) * 1000);

        if ($body !== false && !empty($body)) {
            $is_xml = (stripos($body, '<rss') !== false || stripos($body, '<feed') !== false || stripos($body, '<?xml') !== false);
            $results[] = array(
                'label'   => 'رله ' . $relay_idx . ' (' . $host_label . ')',
                'ok'      => true,
                'message' => sprintf('اتصال موفق (HTTP 200%s، %d میلی‌ثانیه)', $is_xml ? ' - فید معتبر' : '', $ms),
            );
        } else {
            if ($e !== 0) {
                $msg = 'cURL error ' . $e . ': ' . $err;
            } elseif ($code === 403) {
                $msg = 'خطای 403: مقدار token با $SECRET داخل فایل fetch-relay.php مطابقت ندارد.';
            } elseif ($code === 404) {
                $msg = 'خطای 404: فایل fetch-relay.php در این مسیر پیدا نشد.';
            } elseif ($code === 200) {
                $msg = 'رله پاسخ داد اما محتوای دریافتی خالی بود.';
            } else {
                $msg = 'خطا با کد وضعیت HTTP: ' . $code;
            }
            $results[] = array(
                'label'   => 'رله ' . $relay_idx . ' (' . $host_label . ')',
                'ok'      => false,
                'message' => $msg,
            );
        }
    }

    if (empty($results)) {
        wp_send_json_error(array('message' => 'لطفاً ابتدا حداقل یک آدرس پروکسی یا آدرس Relay وارد کنید.'));
    }

    wp_send_json_success(array(
        'test_url' => $test_url,
        'results'  => $results,
    ));
}
add_action('wp_ajax_i8_test_proxy_relay', 'i8_ajax_test_proxy_relay_handler');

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