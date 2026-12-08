<?php

if (!defined('I8_DEFAULT_LICENSE_SERVER_ROOT')) {
    define('I8_DEFAULT_LICENSE_SERVER_ROOT', 'https://sardabir.online');
}

/**
 * Normalize a server root URL (ensure scheme, strip trailing slashes and /wp-json/... suffix).
 */
function i8_normalize_server_root_url($url)
{
    $url = trim((string) $url);
    if ($url === '') {
        return I8_DEFAULT_LICENSE_SERVER_ROOT;
    }

    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . ltrim($url, '/');
    }

    // If someone pasted the full REST endpoint, strip back to the site root
    $url = preg_replace('#/wp-json/license/v1/validate/?$#i', '', $url);
    $url = rtrim($url, '/');

    $sanitized = esc_url_raw($url);
    return !empty($sanitized) ? rtrim($sanitized, '/') : I8_DEFAULT_LICENSE_SERVER_ROOT;
}

/**
 * Get the configured license server root URL.
 */
function i8_get_license_server_root_url()
{
    $saved = get_option('i8_license_server_root_url', '');
    if (empty($saved)) {
        return I8_DEFAULT_LICENSE_SERVER_ROOT;
    }
    return i8_normalize_server_root_url($saved);
}

/**
 * Build the full license validation endpoint URL from the configured root domain.
 */
function i8_get_license_validation_url()
{
    return trailingslashit(i8_get_license_server_root_url()) . 'wp-json/license/v1/validate/';
}

/**
 * Check locally whether the stored license metadata is present and not expired.
 */
function i8_is_license_valid_locally()
{
    $secret_code = get_option('i8_secret_code');
    $plan_name   = get_option('i8_plan_name');
    $end_date    = get_option('i8_subscription_end_date');

    if (empty($secret_code) || empty($plan_name) || empty($end_date)) {
        return false;
    }

    $end_timestamp = strtotime($end_date);
    if (!$end_timestamp || $end_timestamp <= time()) {
        return false;
    }

    return true;
}

// Send request to server and get response
function send_license_validation_request($secret_code)
{
    $debug_file     = dirname(dirname(__DIR__)) . '/license_response_debug.json';
    $validation_url = i8_get_license_validation_url();

    $response = wp_remote_post(
        $validation_url,
        array(
            'body' => array(
                'subscription_secret_code' => $secret_code,
                'subscription_site_url'    => home_url()
            ),
            'timeout'    => 20,
            'sslverify'  => false,
            'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        )
    );

    if (is_wp_error($response)) {
        $failures = intval(get_option('i8_license_consecutive_failures', 0)) + 1;
        update_option('i8_license_consecutive_failures', $failures);
        update_option('i8_license_last_error', 'خطا در اتصال به سرور لایسنس: ' . $response->get_error_message());

        $error_info = array(
            'status'        => 'WP_Error',
            'error_message' => $response->get_error_message(),
            'url'           => $validation_url,
            'secret_code'   => $secret_code,
            'site_url'      => home_url(),
            'failures'      => $failures,
        );
        @file_put_contents($debug_file, json_encode($error_info, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        error_log('i8 License Request Error: ' . $response->get_error_message());

        // Deactivate if local subscription is expired or server is unreachable for 2+ consecutive checks
        if (!i8_is_license_valid_locally() || $failures >= 2) {
            cop_expired_subscription_actions();
        }

        return false;
    }

    $body   = wp_remote_retrieve_body($response);
    $status = wp_remote_retrieve_response_code($response);

    error_log('i am client , request status: ' . $status);

    if ($status == 200) {
        $recived_data = json_decode($body, true);

        if (!is_array($recived_data) || empty($recived_data['plan_name']) || empty($recived_data['subscription_end_date'])) {
            $error_info = array(
                'status'      => 'Invalid_JSON_Response',
                'http_code'   => 200,
                'body'        => substr((string) $body, 0, 500),
                'url'         => $validation_url,
                'secret_code' => $secret_code,
                'site_url'    => home_url()
            );
            @file_put_contents($debug_file, json_encode($error_info, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            update_option('i8_license_last_error', 'پاسخ دریافتی از سرور لایسنس معتبر نیست.');
            cop_expired_subscription_actions();
            return false;
        }

        update_option('i8_license_consecutive_failures', 0);
        delete_option('i8_license_last_error');
        update_option('i8_license_last_checked', time());

        $debug_info = array(
            'status'        => 'Success',
            'http_code'     => 200,
            'received_data' => $recived_data,
            'url'           => $validation_url,
            'secret_code'   => $secret_code,
            'site_url'      => home_url()
        );
        @file_put_contents($debug_file, json_encode($debug_info, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $response_data = array(
            'plan_name'               => isset($recived_data['plan_name']) ? $recived_data['plan_name'] : '',
            'subscription_start_date' => isset($recived_data['subscription_start_date']) ? $recived_data['subscription_start_date'] : '',
            'subscription_end_date'   => isset($recived_data['subscription_end_date']) ? $recived_data['subscription_end_date'] : '',
            'plan_duration'           => isset($recived_data['plan_duration']) ? $recived_data['plan_duration'] : '',
            'plan_cron_interval'      => isset($recived_data['plan_cron_interval']) ? $recived_data['plan_cron_interval'] : '',
            'plan_max_post_fetch'     => isset($recived_data['plan_max_post_fetch']) ? $recived_data['plan_max_post_fetch'] : '',
            'resources_data'          => isset($recived_data['resources_data']) ? $recived_data['resources_data'] : array(),
        );
        i8_save_response_license_data($response_data);

        return true;
    } else {
        $error_info = array(
            'status'      => 'HTTP_Error',
            'http_code'   => $status,
            'body'        => $body,
            'url'         => $validation_url,
            'secret_code' => $secret_code,
            'site_url'    => home_url()
        );
        @file_put_contents($debug_file, json_encode($error_info, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        update_option('i8_license_last_error', sprintf('لایسنس نامعتبر یا منقضی شده است (کد وضعیت: %d).', intval($status)));

        cop_expired_subscription_actions();
        return false;
    }
}

// Save " LINCENCE PLAN " RESPONSE DATA to database
function i8_save_response_license_data($recived_data)
{

    $response_data = array(
        'plan_name' => $recived_data['plan_name'],
        'subscription_start_date' => $recived_data['subscription_start_date'],
        'subscription_end_date' => $recived_data['subscription_end_date'],
        'plan_duration' => $recived_data['plan_duration'],
        'plan_cron_interval' => $recived_data['plan_cron_interval'],
        'plan_max_post_fetch' => $recived_data['plan_max_post_fetch'],
        'resources_data' => $recived_data['resources_data'],
    );
    update_option('i8_plan_name', $response_data['plan_name']);
    update_option('i8_subscription_start_date', $response_data['subscription_start_date']);
    update_option('i8_subscription_end_date', $response_data['subscription_end_date']);
    update_option('i8_plan_duration', $response_data['plan_duration']);
    update_option('i8_plan_cron_interval', $response_data['plan_cron_interval']);
    update_option('i8_plan_max_post_fetch', $response_data['plan_max_post_fetch']);

    update_resources_details($response_data['resources_data']);
}

// Save " RESOURCE DETAILS " RESPONSE DATA to database
function update_resources_details($data_array)
{
    global $wpdb;
    $table_name = $wpdb->prefix . 'custom_resource_details';

    // پاک کردن تمام رکوردهای قبلی
    $wpdb->query("TRUNCATE TABLE $table_name");

    // اضافه کردن داده‌های جدید
    foreach ($data_array as $data) {
        $wpdb->insert(
            $table_name,
            array(
                'resource_id' => $data['resource_id'],
                'resource_title' => $data['resource_title'],
                'title_selector' => $data['title_selector'],
                'img_selector' => $data['img_selector'],
                'lead_selector' => $data['lead_selector'],
                'body_selector' => $data['body_selector'],
                'bup_date_selector' => $data['bup_date_selector'],
                'category_selector' => $data['category_selector'],
                'tags_selector' => $data['tags_selector'],
                'escape_elements' => !empty($data['escape_elements']) ? $data['escape_elements'] : '[]',
                'source_root_link' => $data['source_root_link'],
                'source_feed_link' => $data['source_feed_link'],
                'need_to_merge_guid_link' => $data['need_to_merge_guid_link']
            )
        );
    }
}

function truncate_resources_details_table()
{
    global $wpdb;
    $table_name = $wpdb->prefix . 'custom_resource_details';
    $wpdb->query("TRUNCATE TABLE $table_name");
}

// get resources details from database
function get_resources_details()
{
    global $wpdb;
    $table_name = $wpdb->prefix . 'custom_resource_details';
    $data = $wpdb->get_results("SELECT * FROM $table_name");
    // //error_log('i am client:' . print_r($data, true));
    return $data;
}

/**
 * Get array of resource IDs disabled by the client.
 */
function i8_get_disabled_resource_ids()
{
    $disabled = get_option('i8_disabled_resource_ids', array());
    if (!is_array($disabled)) {
        return array();
    }
    return array_values(array_unique(array_map('intval', $disabled)));
}

/**
 * Check whether a specific resource ID is enabled by the client.
 */
function i8_is_resource_enabled($resource_id)
{
    return !in_array(intval($resource_id), i8_get_disabled_resource_ids(), true);
}

/**
 * Get only client-enabled resources for crawling/fetching.
 */
function i8_get_active_resources_details()
{
    $all = get_resources_details();
    if (empty($all) || !is_array($all)) {
        return array();
    }

    $disabled = i8_get_disabled_resource_ids();
    if (empty($disabled)) {
        return $all;
    }

    return array_values(array_filter($all, function ($res) use ($disabled) {
        return !in_array(intval($res->resource_id), $disabled, true);
    }));
}

/**
 * AJAX handler for toggling client-side resource activation.
 */
function i8_ajax_toggle_resource_status()
{
    if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'i8_toggle_resource_nonce')) {
        wp_send_json_error(array('message' => 'خطای امنیتی (Nonce نامعتبر است).'), 403);
    }

    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => 'شما دسترسی لازم را ندارید.'), 403);
    }

    $all_resources = get_resources_details() ?: array();
    $all_ids = array_map(function ($r) {
        return intval($r->resource_id);
    }, $all_resources);

    $disabled = i8_get_disabled_resource_ids();
    $mode = isset($_POST['mode']) ? sanitize_text_field($_POST['mode']) : 'single';

    if ($mode === 'enable_all') {
        $target_ids = isset($_POST['resource_ids']) && is_array($_POST['resource_ids'])
            ? array_map('intval', $_POST['resource_ids'])
            : $all_ids;
        $disabled = array_values(array_diff($disabled, $target_ids));
    } elseif ($mode === 'disable_all') {
        $target_ids = isset($_POST['resource_ids']) && is_array($_POST['resource_ids'])
            ? array_map('intval', $_POST['resource_ids'])
            : $all_ids;
        $disabled = array_values(array_unique(array_merge($disabled, $target_ids)));
    } else {
        $resource_id = isset($_POST['resource_id']) ? intval($_POST['resource_id']) : 0;
        $enabled = isset($_POST['enabled']) ? intval($_POST['enabled']) : 1;

        if ($resource_id <= 0) {
            wp_send_json_error(array('message' => 'شناسه منبع نامعتبر است.'), 400);
        }

        if ($enabled) {
            $disabled = array_values(array_diff($disabled, array($resource_id)));
        } else {
            if (!in_array($resource_id, $disabled, true)) {
                $disabled[] = $resource_id;
            }
        }
    }

    update_option('i8_disabled_resource_ids', $disabled);

    $active_count = count(array_diff($all_ids, $disabled));

    wp_send_json_success(array(
        'disabled_ids' => $disabled,
        'active_count' => $active_count,
        'total_count'  => count($all_ids),
    ));
}
add_action('wp_ajax_i8_toggle_resource_status', 'i8_ajax_toggle_resource_status');

function get_all_source_name()
{
    global $wpdb;
    $table_name = $wpdb->prefix . 'custom_resource_details';
    $data = $wpdb->get_results("SELECT resource_id,resource_title FROM $table_name ORDER BY resource_title ASC");

    return $data;
}

function cop_expired_subscription_actions()
{
    delete_option('i8_plan_name');
    delete_option('i8_subscription_start_date');
    delete_option('i8_subscription_end_date');
    delete_option('i8_plan_duration');
    delete_option('i8_plan_cron_interval');
    delete_option('i8_plan_max_post_fetch');
    truncate_resources_details_table();
    remove_all_feed_on_feeds_table();
}


// Reliable daily license validation via dedicated WP-Cron + Action Scheduler
add_action('i8_daily_license_check_event', 'wp_scheduled_delete_comments');

// Keep legacy hooks for compatibility
add_action('wp_scheduled_delete', 'wp_scheduled_delete_comments');
add_action('wp_login', 'wp_scheduled_delete_comments', 10, 2);

/**
 * Ensure daily license check is scheduled in both WP-Cron and Action Scheduler.
 */
function i8_ensure_daily_license_check_scheduled()
{
    if (!wp_next_scheduled('i8_daily_license_check_event')) {
        wp_schedule_event(time(), 'daily', 'i8_daily_license_check_event');
    }

    if (function_exists('as_next_scheduled_action') && function_exists('as_schedule_recurring_action') && class_exists('ActionScheduler_Store')) {
        try {
            if (!as_next_scheduled_action('i8_daily_license_check_event', array(), 'i8_cronjobs')) {
                as_schedule_recurring_action(time(), DAY_IN_SECONDS, 'i8_daily_license_check_event', array(), 'i8_cronjobs');
            }
        } catch (Throwable $e) {
            error_log('i8: ActionScheduler license schedule error: ' . $e->getMessage());
        }
    }
}
add_action('admin_init', 'i8_ensure_daily_license_check_scheduled');

// why this function is name wp_scheduled_delete_comments ? because this fuction hidden for other developers
function wp_scheduled_delete_comments()
{
    // Prevent duplicate runs within 5 minutes if multiple triggers fire together
    if (get_transient('i8_license_check_running_lock')) {
        return;
    }
    set_transient('i8_license_check_running_lock', 1, 300);

    $secret_code = get_option('i8_secret_code');
    if ($secret_code) {
        send_license_validation_request($secret_code);
        error_log('send license validation request at 24 actions');
    } else {
        send_license_validation_request('0');
        error_log('send license validation request at 24 actions but not found code');
    }
}
