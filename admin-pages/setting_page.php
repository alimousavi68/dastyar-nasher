<?php

defined('ABSPATH') || exit;

// ایجاد صفحه تنظیمات
function publisher_copoilot_setting_page_callback() {
    $updated = false;
    $license_updated = false;
    
    // ۱. پردازش ذخیره لایسنس و دامنه سرور
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && (isset($_POST['cop_secret_code']) || isset($_POST['i8_license_server_root_url']))) {
        if (isset($_POST['i8_license_settings_nonce']) && !wp_verify_nonce($_POST['i8_license_settings_nonce'], 'i8_license_settings_action')) {
            wp_die('عدم دسترسی به دلیل مشکلات امنیتی.');
        }

        if (isset($_POST['i8_license_server_root_url'])) {
            $server_root = i8_normalize_server_root_url($_POST['i8_license_server_root_url']);
            update_option('i8_license_server_root_url', $server_root);
        }

        if (isset($_POST['cop_secret_code'])) {
            $secret_code = sanitize_text_field($_POST['cop_secret_code']);
            update_option('i8_secret_code', $secret_code);
        }
        $license_updated = true;
    }
    
    // ۲. پردازش تنظیمات انتشار
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['publisher_copoilot_settings_group_nonce'])) {
        if (!wp_verify_nonce($_POST['publisher_copoilot_settings_group_nonce'], 'publisher_copoilot_settings_action')) {
            wp_die('عدم دسترسی به دلیل مشکلات امنیتی.');
        }

        $old_daily_post_count = get_option('daily_post_count');
        $new_daily_post_count = isset($_POST['daily_post_count']) ? intval($_POST['daily_post_count']) : 30;
        if ($new_daily_post_count <= 0) $new_daily_post_count = 1;
        update_option('daily_post_count', $new_daily_post_count);

        $old_start_cron_time = get_option('start_cron_time');
        $old_end_cron_time = get_option('end_cron_time');
        $new_start_cron_time = isset($_POST['start_cron_time']) ? sanitize_text_field($_POST['start_cron_time']) : '08:00';
        $new_end_cron_time = isset($_POST['end_cron_time']) ? sanitize_text_field($_POST['end_cron_time']) : '22:00';
        
        update_option('start_cron_time', $new_start_cron_time);
        update_option('end_cron_time', $new_end_cron_time);

        // بررسی تغییرات و فراخوانی اکشن بازنشانی
        if ($old_daily_post_count != $new_daily_post_count || $old_start_cron_time != $new_start_cron_time || $old_end_cron_time != $new_end_cron_time) {
            do_action('i8_action_rebuild_queue'); 
            error_log('i8: settings page: queue settings changed, rebuilding queue.');
        }
        $updated = true;
    }

    // ۳. پردازش تنظیمات پروکسی و سرور واسط (Relay)
    $proxy_updated = false;
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['i8_proxy_settings_nonce'])) {
        if (!wp_verify_nonce($_POST['i8_proxy_settings_nonce'], 'i8_proxy_settings_action')) {
            wp_die('عدم دسترسی به دلیل مشکلات امنیتی.');
        }

        $proxy_url  = isset($_POST['i8_fetch_proxy_url']) ? sanitize_text_field(trim($_POST['i8_fetch_proxy_url'])) : '';
        $proxy_mode = (isset($_POST['i8_fetch_proxy_mode']) && $_POST['i8_fetch_proxy_mode'] === 'always') ? 'always' : 'fallback';
        $raw_relays = isset($_POST['i8_fetch_relay_url']) ? sanitize_textarea_field(wp_unslash($_POST['i8_fetch_relay_url'])) : '';
        $relay_lines = preg_split('/[\r\n]+/', $raw_relays);
        $clean_relays = array();
        foreach ($relay_lines as $rl) {
            $rl = trim($rl);
            if (empty($rl)) {
                continue;
            }
            // Preserve {url} placeholder across esc_url_raw()
            $has_placeholder = (strpos($rl, '{url}') !== false);
            $rl_tmp = $has_placeholder ? str_replace('{url}', '__I8_URL_PLACEHOLDER__', $rl) : $rl;
            $rl_clean = esc_url_raw($rl_tmp);
            if (!empty($rl_clean)) {
                $clean_relays[] = $has_placeholder ? str_replace('__I8_URL_PLACEHOLDER__', '{url}', $rl_clean) : $rl_clean;
            }
        }
        $relay_url = implode("\n", array_unique($clean_relays));

        update_option('i8_fetch_proxy_url', $proxy_url);
        update_option('i8_fetch_proxy_mode', $proxy_mode);
        update_option('i8_fetch_relay_url', $relay_url);
        $proxy_updated = true;
    }

    $i8_fetch_proxy_url  = get_option('i8_fetch_proxy_url', '');
    $i8_fetch_proxy_mode = get_option('i8_fetch_proxy_mode', 'fallback');
    $i8_fetch_relay_url  = get_option('i8_fetch_relay_url', '');

    $daily_post_count = get_option('daily_post_count', 30);
    $start_cron_time = get_option('start_cron_time', '08:00');
    $end_cron_time = get_option('end_cron_time', '22:00');
    
    // دریافت اطلاعات وضعیت لایسنس
    $old_secret_code = get_option('i8_secret_code');
    $server_root_url = function_exists('i8_get_license_server_root_url') ? i8_get_license_server_root_url() : 'https://sardabir.online';
    $response = false;
    if ($old_secret_code) {
        $response = (send_license_validation_request($old_secret_code) === true);
    }
    $license_last_error = get_option('i8_license_last_error', '');

    // Calculations for preview
    $start_parts = explode(':', $start_cron_time);
    $end_parts = explode(':', $end_cron_time);
    $start_seconds = isset($start_parts[0], $start_parts[1]) ? ($start_parts[0] * 3600 + $start_parts[1] * 60) : 0;
    $end_seconds = isset($end_parts[0], $end_parts[1]) ? ($end_parts[0] * 3600 + $end_parts[1] * 60) : 0;
    $interval = ($end_seconds <= $start_seconds) ? (24*3600 - $start_seconds + $end_seconds) : ($end_seconds - $start_seconds);
    $interval_hours = round($interval/3600, 1);
    $post_interval = ($interval_hours > 0 && $daily_post_count > 0) ? round(($interval_hours*60)/$daily_post_count, 1) : 0;

    // دریافت لیست منابع همگام‌سازی شده کلاینت
    global $wpdb;
    $resources_table = $wpdb->prefix . 'custom_resource_details';
    $local_resources = [];
    if ($wpdb->get_var("SHOW TABLES LIKE '$resources_table'") == $resources_table) {
        $local_resources = $wpdb->get_results("SELECT * FROM $resources_table", ARRAY_A);
    }
    if (!is_array($local_resources)) $local_resources = [];
    ?>
    <link rel="stylesheet" href="<?php echo COP_PLUGIN_URL; ?>/assets/css/feed_list.css">
    <link rel="stylesheet" href="<?php echo COP_PLUGIN_URL; ?>/assets/css/bootstrap.rtl.min.css">
    
    <style>
        .app-container {
            max-width: 100% !important;
            margin: 20px 10px;
            direction: rtl !important;
            text-align: right !important;
        }
        .stat-card-custom {
            border: 1px solid var(--tw-slate-200);
            border-radius: 16px;
            padding: 20px;
            background: #ffffff;
            box-shadow: var(--tw-shadow-sm);
            transition: all 0.2s ease;
        }
        .stat-card-custom:hover {
            transform: translateY(-2px);
            box-shadow: var(--tw-shadow-md);
        }
        .i8-settings-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 24px;
        }
        @media (min-width: 1024px) {
            .i8-settings-grid {
                grid-template-columns: 1fr 1fr;
            }
        }
        .i8-card {
            background: #ffffff;
            border: 1px solid var(--tw-slate-200);
            border-radius: 16px;
            padding: 24px;
            box-shadow: var(--tw-shadow-sm);
        }
        .i8-card-title {
            font-size: 16px;
            font-weight: 700;
            color: var(--tw-slate-800);
            margin: 0 0 20px 0;
            display: flex;
            align-items: center;
            gap: 8px;
            border-bottom: 1px solid var(--tw-slate-200);
            padding-bottom: 12px;
        }
        .i8-form-group {
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #ffffff;
            padding: 12px 16px;
            border-radius: 12px;
            border: 1px solid var(--tw-slate-200);
            transition: all 0.2s ease;
        }
        .i8-form-group:hover {
            border-color: var(--tw-slate-300);
            box-shadow: var(--tw-shadow-sm);
        }
        .i8-label-col {
            flex: 1;
            padding-left: 12px;
        }
        .i8-label {
            display: block;
            font-size: 14px;
            font-weight: 600;
            color: var(--tw-slate-800);
            margin-bottom: 4px;
        }
        .i8-description {
            font-size: 12px;
            color: var(--tw-slate-500);
        }
        .i8-input-col {
            width: 160px;
            display: flex;
            justify-content: flex-end;
        }
        .i8-input {
            width: 100%;
            padding: 8px 12px;
            font-size: 14px;
            border: 1px solid var(--tw-slate-200);
            border-radius: 8px;
            outline: none;
            transition: all 0.2s ease;
            text-align: center;
            font-weight: 600;
            color: var(--tw-slate-800);
            background: var(--tw-slate-50);
        }
        .i8-input:focus {
            border-color: #4f46e5;
            background: #ffffff;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
        }
        .i8-preview-box {
            background: linear-gradient(to left, #f8fafc, #f1f5f9);
            border-radius: 12px;
            padding: 20px;
            position: relative;
            overflow: hidden;
            border: 1px solid var(--tw-slate-200);
        }
        .i8-timeline {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 24px;
            position: relative;
            padding: 0 10px;
        }
        .i8-timeline::before {
            content: '';
            position: absolute;
            top: 50%;
            left: 10px;
            right: 10px;
            height: 4px;
            background: var(--tw-slate-200);
            z-index: 1;
            border-radius: 4px;
            transform: translateY(-50%);
        }
        .i8-time-node {
            position: relative;
            z-index: 2;
            background: #ffffff;
            border: 3px solid #4f46e5;
            width: 16px;
            height: 16px;
            border-radius: 50%;
            box-shadow: 0 0 0 4px rgba(255,255,255,0.8);
        }
        .i8-time-node::after {
            content: attr(data-time);
            position: absolute;
            bottom: -24px;
            left: 50%;
            transform: translateX(-50%);
            font-size: 11px;
            font-weight: 700;
            color: var(--tw-slate-700);
            white-space: nowrap;
        }
        .i8-stats-row {
            display: flex;
            gap: 12px;
            margin-bottom: 12px;
        }
        .i8-stat-badge {
            background: #ffffff;
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            color: #4f46e5;
            box-shadow: var(--tw-shadow-sm);
            border: 1px solid var(--tw-slate-200);
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        /* Resource Management Grid & Toggle Switch */
        .i8-resources-toolbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 18px;
            padding-bottom: 14px;
            border-bottom: 1px solid var(--tw-slate-200);
        }
        .i8-resources-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(270px, 1fr));
            gap: 14px;
        }
        .i8-resource-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 14px 16px;
            border-radius: 12px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            transition: all 0.2s ease;
        }
        .i8-resource-card:hover {
            border-color: #4f46e5;
            box-shadow: 0 4px 12px rgba(79, 70, 229, 0.08);
        }
        .i8-resource-card.is-disabled {
            background: #f8fafc;
            border-color: #e2e8f0;
            opacity: 0.72;
        }
        .i8-resource-info {
            min-width: 0;
            flex: 1;
        }
        .i8-resource-title {
            font-size: 14px;
            font-weight: 700;
            color: #1e293b;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            margin-bottom: 4px;
        }
        .i8-resource-meta {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .i8-resource-domain {
            font-size: 11.5px;
            color: #64748b;
            direction: ltr;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 170px;
        }
        .i8-resource-pill {
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 999px;
        }
        .i8-resource-pill.active {
            background: #dcfce7;
            color: #15803d;
        }
        .i8-resource-pill.disabled {
            background: #fee2e2;
            color: #b91c1c;
        }
        .i8-switch {
            position: relative;
            display: inline-block;
            width: 44px;
            height: 24px;
            flex-shrink: 0;
        }
        .i8-switch input {
            opacity: 0;
            width: 0;
            height: 0;
        }
        .i8-slider {
            position: absolute;
            cursor: pointer;
            top: 0; left: 0; right: 0; bottom: 0;
            background-color: #cbd5e1;
            transition: .25s;
            border-radius: 24px;
        }
        .i8-slider:before {
            position: absolute;
            content: "";
            height: 18px;
            width: 18px;
            left: 3px;
            bottom: 3px;
            background-color: white;
            transition: .25s;
            border-radius: 50%;
            box-shadow: 0 1px 3px rgba(0,0,0,0.2);
        }
        .i8-switch input:checked + .i8-slider {
            background-color: #4f46e5;
        }
        .i8-switch input:checked + .i8-slider:before {
            transform: translateX(20px);
        }
        .i8-filter-btn {
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #475569;
            font-size: 12.5px;
            font-weight: 600;
            padding: 6px 12px;
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .i8-filter-btn.active {
            background: #4f46e5;
            color: #ffffff;
            border-color: #4f46e5;
        }
        .i8-toast {
            position: fixed;
            bottom: 24px;
            left: 24px;
            background: #1e293b;
            color: #ffffff;
            padding: 10px 18px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
            box-shadow: 0 10px 25px rgba(0,0,0,0.18);
            z-index: 100000;
            display: none;
            direction: rtl;
        }
    </style>

    <?php
    if (!function_exists('i8_setting_to_persian_num')) {
        function i8_setting_to_persian_num($number) {
            $english_digits = array('0', '1', '2', '3', '4', '5', '6', '7', '8', '9');
            $persian_digits = array('۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹');
            return str_replace($english_digits, $persian_digits, (string)$number);
        }
    }
    ?>

    <div class="app-container">
        <!-- Header -->
        <div class="sticky-header-bar d-flex flex-wrap flex-xl-nowrap align-items-center justify-content-between gap-3 p-3 mb-4 shadow-sm-soft border bg-white rounded-xl" style="position: sticky; top: 32px; z-index: 100; direction: rtl !important;">
            <div class="d-flex align-items-center gap-2 pe-xl-3">
                <div class="radar-container me-2">
                    <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#4f46e5" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="radar-scanner-icon">
                        <circle cx="12" cy="12" r="3"></circle>
                        <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                    </svg>
                    <span class="radar-pulse-ring"></span>
                </div>
                <div>
                    <span class="fs-5 fw-bolder text-slate-800" style="white-space: nowrap;">تنظیمات و لایسنس دستیار ناشر</span>
                    <div class="text-slate-500" style="font-size: 12px; margin-top: 2px;">پیکربندی هوشمند زمان‌بندی، انتشار خودکار مطالب و مدیریت وضعیت فعال‌سازی افزونه</div>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2">
                <button type="button" onclick="document.getElementById('i8ResourceModal').style.display='flex'" class="btn fw-bold" style="background:#4f46e5; color:#fff; font-size:13px; border-radius:8px; padding:6px 12px; border:none; display:flex; align-items:center; gap:6px; box-shadow:0 1px 2px rgba(0,0,0,0.05);">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                        <polyline points="14 2 14 8 20 8"></polyline>
                        <line x1="16" y1="13" x2="8" y2="13"></line>
                        <line x1="16" y1="17" x2="8" y2="17"></line>
                        <polyline points="10 9 9 9 8 9"></polyline>
                    </svg>
                    مشاهده سلکتورهای منابع
                </button>
                <?php if ($response === true): ?>
                    <span class="badge-status-published fs-7 px-3 py-2 fw-bold" style="background-color: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0;">لایسنس فعال و معتبر است</span>
                <?php else: ?>
                    <span class="badge-status-draft fs-7 px-3 py-2 fw-bold" style="background-color: #fee2e2; color: #dc2626; border: 1px solid #fca5a5;">کد لایسنس نامعتبر یا منقضی شده است</span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Success/Error Alerts -->
        <?php if ($updated): ?>
            <div class="d-flex align-items-center gap-2 p-3 mb-4 rounded-xl" style="background-color: #f0fdf4; border: 1px solid #bbf7d0; color: #15803d; font-weight: 600; font-size: 14px;">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                    <polyline points="20 6 9 17 4 12"></polyline>
                </svg>
                <span>تنظیمات با موفقیت ذخیره شد. صف انتشار به زودی بر اساس تنظیمات جدید بازسازی می‌شود.</span>
            </div>
        <?php endif; ?>

        <?php if ($license_updated): ?>
            <div class="d-flex align-items-center gap-2 p-3 mb-4 rounded-xl" style="background-color: #f0fdf4; border: 1px solid #bbf7d0; color: #15803d; font-weight: 600; font-size: 14px;">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                    <polyline points="20 6 9 17 4 12"></polyline>
                </svg>
                <span>لایسنس با موفقیت به‌روزرسانی شد.</span>
            </div>
        <?php endif; ?>

        <?php if ($proxy_updated): ?>
            <div class="d-flex align-items-center gap-2 p-3 mb-4 rounded-xl" style="background-color: #f0fdf4; border: 1px solid #bbf7d0; color: #15803d; font-weight: 600; font-size: 14px;">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                    <polyline points="20 6 9 17 4 12"></polyline>
                </svg>
                <span>تنظیمات پروکسی و سرور واسط با موفقیت ذخیره شد.</span>
            </div>
        <?php endif; ?>

        <!-- Section 1: License Activation Form -->
        <div class="i8-card mb-4" style="direction: rtl !important;">
            <h2 class="i8-card-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" class="text-primary">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                </svg>
                فعال‌سازی و کلید لایسنس
            </h2>
            <?php if ($response !== true && !empty($license_last_error)): ?>
                <div class="d-flex align-items-center gap-2 p-3 mb-3 rounded-xl" style="background-color: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; font-weight: 600; font-size: 13px;">
                    <span><?php echo esc_html($license_last_error); ?></span>
                </div>
            <?php endif; ?>
            <form action="" method="post" class="filter-bar-card d-flex flex-wrap align-items-center gap-3 m-0" style="background: transparent; border: none; padding: 0; box-shadow: none;">
                <?php wp_nonce_field('i8_license_settings_action', 'i8_license_settings_nonce'); ?>
                <div class="filter-input-group d-flex align-items-center gap-2 flex-grow-1" style="min-width: 260px; max-width: 380px; background: var(--tw-slate-50);">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" class="text-slate-400">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="2" y1="12" x2="22" y2="12"></line>
                        <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path>
                    </svg>
                    <input type="url" value="<?php echo esc_attr($server_root_url); ?>" name="i8_license_server_root_url" placeholder="https://example.com" title="دامنه اصلی (Root) سایت سرور لایسنس و منابع" style="direction: ltr; text-align: left; border: none; background: transparent; outline: none; font-size: 13.5px; width: 100%;">
                </div>
                <div class="filter-input-group d-flex align-items-center gap-2 flex-grow-1" style="min-width: 260px; max-width: 420px; background: var(--tw-slate-50);">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" class="text-slate-400">
                        <path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/>
                    </svg>
                    <input type="text" value="<?php echo esc_attr($old_secret_code); ?>" name="cop_secret_code" placeholder="کد مخفی لایسنس خود را وارد نمایید..." style="direction: ltr; text-align: left; border: none; background: transparent; outline: none; font-size: 13.5px; width: 100%;">
                </div>
                <button type="submit" class="btn btn-icon-primary btn-icon w-auto px-4" style="height: 42px; gap: 8px;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                        <path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/>
                    </svg>
                    ثبت و فعال‌سازی لایسنس
                </button>
            </form>
            <div class="text-slate-500 mt-2" style="font-size: 12px;">
                آدرس ریشه سرور (بدون <code>/wp-json/...</code>، مثلاً <code>https://sardabir.online</code>) — مسیر نهایی: <code dir="ltr"><?php echo esc_html(i8_get_license_validation_url()); ?></code>
            </div>
        </div>

        <!-- Section 2: Subscription Info Cards (Only if Valid) -->
        <?php if ($response): 
            $i8_plan_name = (get_option('i8_plan_name')) ? get_option('i8_plan_name') : '-';
            $i8_subscription_start_date = (get_option('i8_subscription_start_date')) ? get_option('i8_subscription_start_date') : '-';
            $i8_subscription_end_date = (get_option('i8_subscription_end_date')) ? get_option('i8_subscription_end_date') : '-';
            $i8_plan_duration = (get_option('i8_plan_duration')) ? get_option('i8_plan_duration') : '-';
            $i8_plan_cron_interval = (get_option('i8_plan_cron_interval')) ? get_option('i8_plan_cron_interval') : '-';
            $i8_plan_max_post_fetch = (get_option('i8_plan_max_post_fetch')) ? get_option('i8_plan_max_post_fetch') : '-';
            
            $start_jalali = @\i8_jDateTime::convertFormatToFormat('Y/m/d - H:i', 'Y-m-d H:i:s', $i8_subscription_start_date);
            $end_jalali = @\i8_jDateTime::convertFormatToFormat('Y/m/d - H:i', 'Y-m-d H:i:s', $i8_subscription_end_date);
            
            $cron_interval_minutes = '-';
            $schedules = wp_get_schedules();
            if (isset($schedules['i8_pc_post_publisher_cron'])) {
                $cron_interval_minutes = intval($schedules['i8_pc_post_publisher_cron']['interval'] / 60);
            }
        ?>
            <div class="row g-3 mb-4" style="direction: rtl !important;">
                <!-- Plan Name -->
                <div class="col-12 col-sm-6 col-md-4 col-xl-3">
                    <div class="stat-card-custom d-flex align-items-center justify-content-start gap-3">
                        <div class="i8-stat-icon" style="background: rgba(79, 70, 229, 0.1); color: #4f46e5;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>
                            </svg>
                        </div>
                        <div class="d-flex flex-column text-start">
                            <span class="text-slate-500" style="font-size: 12px; font-weight: 500;">نوع اشتراک لایسنس</span>
                            <span class="text-slate-800 fw-bolder mt-1" style="font-size: 15px;"><?php echo esc_html($i8_plan_name); ?></span>
                        </div>
                    </div>
                </div>

                <!-- Duration -->
                <div class="col-12 col-sm-6 col-md-4 col-xl-3">
                    <div class="stat-card-custom d-flex align-items-center justify-content-start gap-3">
                        <div class="i8-stat-icon" style="background: rgba(16, 185, 129, 0.1); color: #10b981;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                                <line x1="16" y1="2" x2="16" y2="6"></line>
                                <line x1="8" y1="2" x2="8" y2="6"></line>
                                <line x1="3" y1="10" x2="21" y2="10"></line>
                            </svg>
                        </div>
                        <div class="d-flex flex-column text-start">
                            <span class="text-slate-500" style="font-size: 12px; font-weight: 500;">مدت اعتبار کل طرح</span>
                            <span class="text-slate-800 fw-bolder mt-1" style="font-size: 15px;"><?php echo i8_setting_to_persian_num($i8_plan_duration); ?> روز</span>
                        </div>
                    </div>
                </div>

                <!-- Start Date -->
                <div class="col-12 col-sm-6 col-md-4 col-xl-3">
                    <div class="stat-card-custom d-flex align-items-center justify-content-start gap-3">
                        <div class="i8-stat-icon" style="background: rgba(59, 130, 246, 0.1); color: #3b82f6;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <circle cx="12" cy="12" r="10"></circle>
                                <polyline points="12 6 12 12 16 14"></polyline>
                            </svg>
                        </div>
                        <div class="d-flex flex-column text-start">
                            <span class="text-slate-500" style="font-size: 12px; font-weight: 500;">تاریخ شروع اشتراک</span>
                            <span class="text-slate-800 fw-bolder mt-1" style="font-size: 13.5px; direction: ltr; text-align: right;"><?php echo i8_setting_to_persian_num($start_jalali ?: $i8_subscription_start_date); ?></span>
                        </div>
                    </div>
                </div>

                <!-- End Date -->
                <div class="col-12 col-sm-6 col-md-4 col-xl-3">
                    <div class="stat-card-custom d-flex align-items-center justify-content-start gap-3">
                        <div class="i8-stat-icon" style="background: rgba(239, 68, 68, 0.1); color: #ef4444;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <circle cx="12" cy="12" r="10"></circle>
                                <line x1="12" y1="8" x2="12" y2="12"></line>
                                <line x1="12" y1="16" x2="12.01" y2="16"></line>
                            </svg>
                        </div>
                        <div class="d-flex flex-column text-start">
                            <span class="text-slate-500" style="font-size: 12px; font-weight: 500;">تاریخ انقضای لایسنس</span>
                            <span class="text-slate-800 fw-bolder mt-1" style="font-size: 13.5px; direction: ltr; text-align: right;"><?php echo i8_setting_to_persian_num($end_jalali ?: $i8_subscription_end_date); ?></span>
                        </div>
                    </div>
                </div>

                <!-- Limit -->
                <div class="col-12 col-sm-6 col-md-4 col-xl-3">
                    <div class="stat-card-custom d-flex align-items-center justify-content-start gap-3">
                        <div class="i8-stat-icon" style="background: rgba(124, 58, 237, 0.1); color: #7c3aed;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <path d="M4 22V4c0-.5.2-1 .6-1.4C5 2.2 5.5 2 6 2h12c.5 0 1 .2 1.4.6.4.4.6.9.6 1.4v18l-7-4-7 4z"/>
                            </svg>
                        </div>
                        <div class="d-flex flex-column text-start">
                            <span class="text-slate-500" style="font-size: 12px; font-weight: 500;">محدودیت روزانه انتشار</span>
                            <span class="text-slate-800 fw-bolder mt-1" style="font-size: 15px;"><?php echo i8_setting_to_persian_num($i8_plan_max_post_fetch); ?> پست</span>
                        </div>
                    </div>
                </div>

                <!-- Done Today -->
                <div class="col-12 col-sm-6 col-md-4 col-xl-3">
                    <div class="stat-card-custom d-flex align-items-center justify-content-start gap-3">
                        <div class="i8-stat-icon" style="background: rgba(14, 116, 144, 0.1); color: #0e7490;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <path d="M12 20h9M3 20v-8c0-2.2 1.8-4 4-4h10c2.2 0 4 1.8 4 4v8M3 10V6c0-1.1.9-2 2-2h14c1.1 0 2 .9 2 2v4"/>
                            </svg>
                        </div>
                        <div class="d-flex flex-column text-start">
                            <span class="text-slate-500" style="font-size: 12px; font-weight: 500;">پست‌های منتشرشده امروز</span>
                            <span class="text-slate-800 fw-bolder mt-1" style="font-size: 15px;"><?php echo i8_setting_to_persian_num(get_option('daily_post_count_for_schedule', 0)); ?> پست</span>
                        </div>
                    </div>
                </div>

                <!-- Feed Frequency -->
                <div class="col-12 col-sm-6 col-md-4 col-xl-3">
                    <div class="stat-card-custom d-flex align-items-center justify-content-start gap-3">
                        <div class="i8-stat-icon" style="background: rgba(245, 158, 11, 0.1); color: #f59e0b;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/>
                            </svg>
                        </div>
                        <div class="d-flex flex-column text-start">
                            <span class="text-slate-500" style="font-size: 12px; font-weight: 500;">تناوب بررسی فیدها</span>
                            <span class="text-slate-800 fw-bolder mt-1" style="font-size: 15px;"><?php echo esc_html($i8_plan_cron_interval); ?></span>
                        </div>
                    </div>
                </div>

                <!-- Local Cron frequency -->
                <div class="col-12 col-sm-6 col-md-4 col-xl-3">
                    <div class="stat-card-custom d-flex align-items-center justify-content-start gap-3">
                        <div class="i8-stat-icon" style="background: rgba(100, 116, 139, 0.1); color: #64748b;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                <rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect>
                                <rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect>
                            </svg>
                        </div>
                        <div class="d-flex flex-column text-start">
                            <span class="text-slate-500" style="font-size: 12px; font-weight: 500;">تناوب کرون‌جاب محلی</span>
                            <span class="text-slate-800 fw-bolder mt-1" style="font-size: 15px;"><?php echo i8_setting_to_persian_num($cron_interval_minutes); ?> دقیقه</span>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Section 3: Cron Schedule Settings Grid -->
        <form method="post" action="" style="direction: rtl !important;" class="m-0">
            <?php wp_nonce_field('publisher_copoilot_settings_action', 'publisher_copoilot_settings_group_nonce'); ?>
            
            <div class="i8-settings-grid">
                <!-- Config Card -->
                <div class="i8-card">
                    <h2 class="i8-card-title">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" class="text-primary">
                            <circle cx="12" cy="12" r="10"></circle>
                            <polyline points="12 6 12 12 16 14"></polyline>
                        </svg>
                        زمان‌بندی انتشار فیدها
                    </h2>
                    
                    <div class="i8-form-group">
                        <div class="i8-label-col">
                            <span class="i8-label">ساعت شروع کار کرون جاب</span>
                            <span class="i8-description">اولین زمان در روز که انتشار مطالب آغاز می‌شود.</span>
                        </div>
                        <div class="i8-input-col">
                            <input type="time" name="start_cron_time" class="i8-input" value="<?php echo esc_attr($start_cron_time); ?>" required />
                        </div>
                    </div>

                    <div class="i8-form-group">
                        <div class="i8-label-col">
                            <span class="i8-label">ساعت پایان کار کرون جاب</span>
                            <span class="i8-description">آخرین زمانی که انتشار مطالب در روز متوقف می‌شود.</span>
                        </div>
                        <div class="i8-input-col">
                            <input type="time" name="end_cron_time" class="i8-input" value="<?php echo esc_attr($end_cron_time); ?>" required />
                        </div>
                    </div>

                    <div class="i8-form-group">
                        <div class="i8-label-col">
                            <span class="i8-label">تعداد اخبار روزانه (هدف انتشار)</span>
                            <span class="i8-description">سیستم با توجه به ساعات کاری، فواصل منظم را محاسبه می‌کند.</span>
                        </div>
                        <div class="i8-input-col">
                            <input type="number" min="1" max="500" name="daily_post_count" class="i8-input" value="<?php echo esc_attr($daily_post_count); ?>" required />
                        </div>
                    </div>

                    <button type="submit" class="btn btn-icon-primary btn-icon w-100 py-3 mt-3" style="height: 48px; gap: 8px;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                            <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path>
                            <polyline points="17 21 17 13 7 13 7 21"></polyline>
                            <polyline points="7 3 7 8 15 8"></polyline>
                        </svg>
                        ذخیره و اعمال معماری جدید
                    </button>
                </div>

                <!-- Preview Card -->
                <div class="i8-card">
                    <h2 class="i8-card-title">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" class="text-primary">
                            <line x1="18" y1="20" x2="18" y2="10"></line>
                            <line x1="12" y1="20" x2="12" y2="4"></line>
                            <line x1="6" y1="20" x2="6" y2="14"></line>
                        </svg>
                        پیش‌نمایش توزیع پست‌ها
                    </h2>
                    
                    <div class="i8-preview-box">
                        <div class="i8-stats-row">
                            <div class="i8-stat-badge">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                    <circle cx="12" cy="12" r="10"></circle>
                                    <polyline points="12 6 12 12 16 14"></polyline>
                                </svg>
                                <span><?php echo i8_setting_to_persian_num($interval_hours); ?> ساعت کار مداوم</span>
                            </div>
                            <div class="i8-stat-badge">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                    <polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon>
                                </svg>
                                <span>یک پست هر <?php echo i8_setting_to_persian_num($post_interval); ?> دقیقه</span>
                            </div>
                        </div>
                        
                        <div class="i8-timeline">
                            <div class="i8-time-node" data-time="<?php echo esc_attr(i8_setting_to_persian_num($start_cron_time)); ?>" title="شروع"></div>
                            <div class="i8-time-node" style="transform: scale(0.6); opacity: 0.5;"></div>
                            <div class="i8-time-node" style="transform: scale(0.6); opacity: 0.5;"></div>
                            <div class="i8-time-node" style="transform: scale(0.6); opacity: 0.5;"></div>
                            <div class="i8-time-node" style="transform: scale(0.6); opacity: 0.5;"></div>
                            <div class="i8-time-node" data-time="<?php echo esc_attr(i8_setting_to_persian_num($end_cron_time)); ?>" title="پایان"></div>
                        </div>
                        <p style="margin-top: 40px; font-size: 13px; color: var(--tw-slate-500); text-align: center; margin-bottom: 0;">
                            در این بازه زمانی، سیستم به صورت کاملاً یکنواخت <?php echo esc_html(i8_setting_to_persian_num($daily_post_count)); ?> جایگاه انتشار را برای اخبار شما ایجاد خواهد کرد.
                        </p>
                    </div>
                </div>
            </div>
        </form>

        <!-- Section 3.5: Network / Proxy / Relay Settings -->
        <div class="i8-card mt-4" style="direction: rtl !important;">
            <h2 class="i8-card-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" class="text-primary">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                </svg>
                عبور از محدودیت شبکه و پروکسی (برای منابع مسدودشده)
            </h2>
            <p class="text-slate-500 mb-3" style="font-size: 12.5px;">
                اگر هاست سایت شما خارج از ایران است یا برخی خبرگزاری‌ها (مانند افکارنیوز) آی‌پی سرور شما را با خطای <code>cURL error 28: Connection timed out</code> مسدود کرده‌اند، می‌توانید یک پروکسی (HTTP/SOCKS5) یا آدرس سرور واسط (Relay) با آی‌پی ایران تنظیم کنید تا در صورت خطای اتصال، واکشی به‌صورت خودکار از آن مسیر انجام شود.
            </p>
            <form method="post" action="" class="m-0">
                <?php wp_nonce_field('i8_proxy_settings_action', 'i8_proxy_settings_nonce'); ?>
                <div class="row g-3">
                    <div class="col-12 col-md-5">
                        <label class="i8-label">آدرس پروکسی (HTTP / SOCKS5)</label>
                        <input type="text" name="i8_fetch_proxy_url" value="<?php echo esc_attr($i8_fetch_proxy_url); ?>" placeholder="socks5://user:pass@1.2.3.4:1080" class="i8-input" style="direction: ltr; text-align: left; font-weight: 500;">
                        <span class="i8-description">مثال: <code>http://ip:port</code> یا <code>socks5://user:pass@ip:port</code></span>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="i8-label">نحوه استفاده از پروکسی</label>
                        <select name="i8_fetch_proxy_mode" class="i8-input" style="text-align: right; font-weight: 500;">
                            <option value="fallback" <?php selected($i8_fetch_proxy_mode, 'fallback'); ?>>هوشمند (فقط هنگام خطای اتصال)</option>
                            <option value="always" <?php selected($i8_fetch_proxy_mode, 'always'); ?>>همیشه برای همه منابع</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="i8-label">آدرس‌های سرور واسط / Relay (اختیاری - چند خطی)</label>
                        <textarea name="i8_fetch_relay_url" rows="3" placeholder="https://iran-server1.com/fetch-relay.php?token=KEY&amp;url=&#10;https://iran-server2.com/fetch-relay.php?token=KEY&amp;url=" class="i8-input" style="direction: ltr; text-align: left; font-weight: 500; font-size: 12px; line-height: 1.5;"><?php echo esc_textarea($i8_fetch_relay_url); ?></textarea>
                        <span class="i8-description">در هر خط یک آدرس وارد کنید. در صورت خطای اولی، به‌صورت خودکار سراغ بعدی می‌رود (پشتیبانی از <code>?url=</code> یا <code>{url}</code>).</span>
                        <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                            <button type="button" id="i8DownloadRelayPhpBtn" class="btn btn-sm" style="background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; border-radius:8px; font-size:11.5px; font-weight:600; padding:4px 10px;">
                                دانلود فایل fetch-relay.php
                            </button>
                            <button type="button" onclick="document.getElementById('i8RelayGuideModal').style.display='flex'" class="btn btn-sm" style="background:#f8fafc; color:#475569; border:1px solid #cbd5e1; border-radius:8px; font-size:11.5px; font-weight:600; padding:4px 10px;">
                                راهنمای نصب و کد
                            </button>
                        </div>
                    </div>
                </div>
                <div class="mt-3 d-flex flex-wrap align-items-center gap-2">
                    <button type="submit" class="btn btn-icon-primary btn-icon w-auto px-4" style="height: 40px;">ذخیره تنظیمات شبکه</button>
                    <input type="url" id="i8NetworkTestTargetUrl" value="https://www.afkarnews.com/feeds/" placeholder="آدرس تست (مثلاً فید افکارنیوز)" class="i8-input" style="max-width: 280px; height: 40px; direction: ltr; text-align: left; font-size: 12px; font-weight: 500;" title="آدرس فیدی که می‌خواهید ارتباط از طریق پروکسی یا رله به آن تست شود">
                    <button type="button" id="i8TestNetworkBtn" class="btn w-auto px-3" style="height: 40px; background:#f0fdf4; color:#15803d; border:1px solid #bbf7d0; border-radius:10px; font-size:13px; font-weight:600;">
                        تست ارتباط پروکسی / رله
                    </button>
                </div>
                <div id="i8NetworkTestResultBox" class="mt-3" style="display:none; padding: 12px 16px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 13px;"></div>
            </form>
        </div>

        <!-- Section 4: Client-Side Resource Activation Management -->
        <?php
        $disabled_resource_ids = function_exists('i8_get_disabled_resource_ids') ? i8_get_disabled_resource_ids() : array();
        $total_resources_count = count($local_resources);
        $active_resources_count = 0;
        foreach ($local_resources as $res_item) {
            if (!in_array(intval($res_item['resource_id']), $disabled_resource_ids, true)) {
                $active_resources_count++;
            }
        }
        $toggle_resource_nonce = wp_create_nonce('i8_toggle_resource_nonce');
        ?>
        <div class="i8-card mt-4" style="direction: rtl !important;">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3" style="border-bottom: 1px solid var(--tw-slate-200);">
                <h2 class="i8-card-title m-0 p-0" style="border: none;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" class="text-primary">
                        <path d="M4 11a9 9 0 0 1 9 9"></path>
                        <path d="M4 4a16 16 0 0 1 16 16"></path>
                        <circle cx="5" cy="19" r="1"></circle>
                    </svg>
                    مدیریت منابع خبری مجاز
                </h2>
                <span id="i8ResourcesCounterBadge" class="i8-stat-badge" style="color: #15803d; background: #f0fdf4; border-color: #bbf7d0;">
                    <?php echo i8_setting_to_persian_num($active_resources_count); ?> از <?php echo i8_setting_to_persian_num($total_resources_count); ?> منبع فعال
                </span>
            </div>

            <?php if (empty($local_resources)): ?>
                <div class="text-center py-4 text-slate-500" style="font-size: 13.5px;">
                    هنوز هیچ منبعی همگام‌سازی نشده است. پس از فعال‌سازی لایسنس، منابع مجاز شما در این بخش نمایش داده می‌شوند.
                </div>
            <?php else: ?>
                <div class="i8-resources-toolbar">
                    <div class="d-flex flex-wrap align-items-center gap-2 flex-grow-1">
                        <input type="text" id="i8ResourceSearchInput" placeholder="جستجوی نام منبع یا دامنه..." style="min-width: 220px; max-width: 300px; padding: 7px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; outline: none; background: #f8fafc;">
                        <div class="d-flex align-items-center gap-1">
                            <button type="button" class="i8-filter-btn active" data-filter="all">همه</button>
                            <button type="button" class="i8-filter-btn" data-filter="active">فعال‌ها</button>
                            <button type="button" class="i8-filter-btn" data-filter="disabled">غیرفعال‌ها</button>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" id="i8EnableAllResourcesBtn" class="i8-filter-btn" style="color: #15803d; border-color: #bbf7d0; background: #f0fdf4;">فعال‌سازی همه</button>
                        <button type="button" id="i8DisableAllResourcesBtn" class="i8-filter-btn" style="color: #b91c1c; border-color: #fecaca; background: #fef2f2;">غیرفعال‌سازی همه</button>
                    </div>
                </div>

                <div class="i8-resources-grid" id="i8ResourcesGrid">
                    <?php foreach ($local_resources as $res_item):
                        $res_id = intval($res_item['resource_id']);
                        $is_enabled = !in_array($res_id, $disabled_resource_ids, true);
                        $res_title = !empty($res_item['resource_title']) ? $res_item['resource_title'] : ('منبع #' . $res_id);
                        $res_domain = !empty($res_item['source_root_link']) ? $res_item['source_root_link'] : '';
                    ?>
                        <div class="i8-resource-card <?php echo $is_enabled ? '' : 'is-disabled'; ?>"
                             data-resource-id="<?php echo esc_attr($res_id); ?>"
                             data-status="<?php echo $is_enabled ? 'active' : 'disabled'; ?>"
                             data-search="<?php echo esc_attr(function_exists('mb_strtolower') ? mb_strtolower($res_title . ' ' . $res_domain) : strtolower($res_title . ' ' . $res_domain)); ?>">
                            <div class="i8-resource-info">
                                <div class="i8-resource-title" title="<?php echo esc_attr($res_title); ?>">
                                    <?php echo esc_html($res_title); ?>
                                </div>
                                <div class="i8-resource-meta">
                                    <span class="i8-resource-pill <?php echo $is_enabled ? 'active' : 'disabled'; ?>">
                                        <?php echo $is_enabled ? 'فعال' : 'غیرفعال'; ?>
                                    </span>
                                    <?php if ($res_domain): ?>
                                        <span class="i8-resource-domain" title="<?php echo esc_attr($res_domain); ?>">
                                            <?php echo esc_html($res_domain); ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <label class="i8-switch" title="فعال / غیرفعال کردن واکشی از این منبع">
                                <input type="checkbox" class="i8-resource-toggle-input" data-resource-id="<?php echo esc_attr($res_id); ?>" <?php checked($is_enabled); ?>>
                                <span class="i8-slider"></span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div id="i8ResourcesEmptyFilter" class="text-center py-4 text-slate-500" style="display:none; font-size: 13px;">
                    منبعی با این مشخصات یافت نشد.
                </div>
            <?php endif; ?>
        </div>

        <div id="i8ResourceToast" class="i8-toast"></div>

        <!-- Modal for Relay Setup Guide & Code -->
        <div id="i8RelayGuideModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.6); z-index:99999; align-items:center; justify-content:center; direction:rtl; backdrop-filter:blur(4px);">
            <div style="background:#ffffff; width:92%; max-width:680px; border-radius:16px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1); overflow:hidden; display:flex; flex-direction:column; max-height:85vh; border:1px solid #e2e8f0;">
                <div style="padding:16px 24px; border-bottom:1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:center; background:#f8fafc;">
                    <h3 style="margin:0; font-size:15.5px; font-weight:700; color:#1e293b;">راهنمای راه‌اندازی سرور واسط (Relay) روی هاست ایران</h3>
                    <button type="button" onclick="document.getElementById('i8RelayGuideModal').style.display='none'" style="background:#f1f5f9; border:none; width:32px; height:32px; border-radius:50%; cursor:pointer; color:#64748b; font-weight:bold;">✕</button>
                </div>
                <div style="padding:20px 24px; overflow-y:auto; font-size:13px; color:#334155; line-height:1.8;">
                    <ol style="padding-right:18px; margin-bottom:16px;">
                        <li>فایل <code>fetch-relay.php</code> را دانلود کنید (یا کد زیر را در فایلی با همین نام ذخیره کنید).</li>
                        <li>مقدار <code>$SECRET</code> داخل فایل را به یک کلید امنیتی دلخواه تغییر دهید.</li>
                        <li>فایل را روی یک هاست یا سرور داخل ایران (مثلاً در روت سایت) آپلود کنید.</li>
                        <li>آدرس نهایی را به شکل زیر در کادر <strong>آدرس‌های سرور واسط</strong> وارد کنید:<br>
                            <code dir="ltr" style="display:inline-block; background:#f1f5f9; padding:4px 8px; border-radius:6px; margin-top:4px;">https://iran-host.ir/fetch-relay.php?token=YOUR_SECRET&amp;url=</code>
                        </li>
                        <li>برای افزونگی (Failover)، می‌توانید در هر خط یک آدرس سرور ایران دیگر قرار دهید.</li>
                    </ol>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <strong style="font-size:12.5px;">کد فایل <code>fetch-relay.php</code>:</strong>
                        <button type="button" id="i8CopyRelayCodeBtn" class="btn btn-sm" style="background:#4f46e5; color:#fff; border:none; border-radius:6px; font-size:11.5px; padding:4px 10px;">کپی کد</button>
                    </div>
                    <pre id="i8RelayCodePreview" dir="ltr" style="background:#0f172a; color:#e2e8f0; padding:14px; border-radius:10px; font-size:11.5px; overflow-x:auto; text-align:left; margin:0;"></pre>
                </div>
            </div>
        </div>

        <!-- Modal for Resource Selectors -->
        <div id="i8ResourceModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.6); z-index:99999; align-items:center; justify-content:center; direction:rtl; backdrop-filter:blur(4px);">
            <div style="background:#ffffff; width:90%; max-width:650px; border-radius:16px; box-shadow:0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04); overflow:hidden; display:flex; flex-direction:column; max-height:85vh; border:1px solid #e2e8f0;">
                <div style="padding:16px 24px; border-bottom:1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:center; background:#f8fafc;">
                    <h3 style="margin:0; font-size:16px; font-weight:700; color:#1e293b; display:flex; align-items:center; gap:8px;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="#4f46e5" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>
                        سلکتورهای ذخیره‌شده کلاینت
                    </h3>
                    <button type="button" onclick="document.getElementById('i8ResourceModal').style.display='none'" style="background:#f1f5f9; border:none; width:32px; height:32px; border-radius:50%; display:flex; align-items:center; justify-content:center; cursor:pointer; color:#64748b; transition:all 0.2s;" onmouseover="this.style.background='#e2e8f0';this.style.color='#0f172a'" onmouseout="this.style.background='#f1f5f9';this.style.color='#64748b'">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                    </button>
                </div>
                <div style="padding:24px; overflow-y:auto; flex-grow:1;">
                    <div style="margin-bottom:24px;">
                        <label style="display:block; font-size:13px; font-weight:600; margin-bottom:8px; color:#475569;">انتخاب منبع (سایت):</label>
                        <select id="i8ResourceSelect" style="width:100%; padding:10px 14px; border:1px solid #cbd5e1; border-radius:8px; font-size:14px; font-family:tahoma,sans-serif; color:#334155; outline:none; background:#f8fafc; cursor:pointer;">
                            <option value="">-- یک منبع را انتخاب کنید --</option>
                        </select>
                    </div>
                    <div id="i8ResourceDetails" style="display:none; background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:20px;">
                        <!-- JS renders content here -->
                    </div>
                </div>
            </div>
        </div>

    </div>
    <script>
        var i8LocalResources = <?php echo json_encode($local_resources, JSON_UNESCAPED_UNICODE); ?>;
        
        jQuery(document).ready(function($) {
            var $select = $('#i8ResourceSelect');
            var $details = $('#i8ResourceDetails');

            // Populate select
            if (i8LocalResources && i8LocalResources.length > 0) {
                $.each(i8LocalResources, function(index, res) {
                    $select.append($('<option>', {
                        value: res.resource_id,
                        text: res.resource_title || ('منبع #' + res.resource_id)
                    }));
                });
            } else {
                $select.html('<option value="">-- هیچ منبعی در دیتابیس کلاینت یافت نشد --</option>');
            }

            // Handle selection
            $select.on('change', function() {
                var resId = $(this).val();
                if (!resId) {
                    $details.hide();
                    return;
                }

                var resData = i8LocalResources.find(function(r) { return r.resource_id == resId; });
                if (!resData) return;

                var html = '<div style="display:flex; flex-direction:column; gap:16px;">';
                
                // Helper to render simple selector row
                function renderSelectorRow(label, selector, icon) {
                    var val = selector ? selector : '<span style="color:#94a3b8;font-size:12px;">خالی</span>';
                    var codeStyle = selector ? 'background:#fff; border:1px solid #cbd5e1; color:#0f172a; padding:4px 8px; border-radius:6px; font-family:monospace; font-size:12px; direction:ltr; display:inline-block;' : '';
                    return '<div style="display:flex; align-items:center; justify-content:space-between; padding-bottom:12px; border-bottom:1px solid #e2e8f0;">' +
                           '<div style="display:flex; align-items:center; gap:8px; font-size:13px; font-weight:600; color:#475569;">' + icon + label + '</div>' +
                           '<div style="' + codeStyle + '">' + escapeHtmlAttr(val) + '</div>' +
                           '</div>';
                }

                function escapeHtmlAttr(str) {
                    if (str === null || str === undefined) return '';
                    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
                }

                var titleIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" stroke="#3b82f6" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 9h16"/><path d="M4 15h16"/><path d="M10 3L8 21"/><path d="M16 3l-2 18"/></svg>';
                var leadIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" stroke="#f59e0b" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="21" y1="10" x2="3" y2="10"/><line x1="21" y1="6" x2="3" y2="6"/><line x1="21" y1="14" x2="3" y2="14"/><line x1="21" y1="18" x2="3" y2="18"/></svg>';
                var bodyIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" stroke="#10b981" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="21" x2="9" y2="9"/></svg>';
                var imgIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" stroke="#8b5cf6" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>';

                html += renderSelectorRow('عنوان:', resData.title_selector, titleIcon);
                html += renderSelectorRow('لید:', resData.lead_selector, leadIcon);
                html += renderSelectorRow('بدنه اصلی:', resData.body_selector, bodyIcon);
                html += renderSelectorRow('تصویر شاخص:', resData.img_selector, imgIcon);

                // Escape elements rendering (with recursive flattening & regex fallback)
                function flattenJsEscape(input) {
                    var res = [];
                    if (!input) return res;
                    if (typeof input === 'string') {
                        var str = input.trim();
                        // Strip leading/trailing quotes
                        if ((str.startsWith("'") && str.endsWith("'")) || (str.startsWith('"') && str.endsWith('"'))) {
                            str = str.substring(1, str.length - 1).trim();
                        }
                        if (str.startsWith('[') && str.endsWith(']')) {
                            try {
                                var parsed = JSON.parse(str);
                                return flattenJsEscape(parsed);
                            } catch(e) {
                                // If JSON.parse fails, it is likely a CSS attribute selector like [class*="ad"]
                                return [str];
                            }
                        }
                        if (str.indexOf('\n') !== -1) {
                            return flattenJsEscape(str.split('\n'));
                        }
                        if (str) res.push(str);
                    } else if (Array.isArray(input)) {
                        $.each(input, function(i, item) {
                            res = res.concat(flattenJsEscape(item));
                        });
                    }
                    return res;
                }

                var escapeElements = flattenJsEscape(resData.escape_elements);

                var escIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" stroke="#ef4444" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>';
                html += '<div style="display:flex; flex-direction:column; gap:12px;">';
                html += '<div style="display:flex; align-items:center; gap:8px; font-size:13px; font-weight:600; color:#475569;">' + escIcon + 'المان‌های حذف‌شونده:</div>';
                
                if (escapeElements && escapeElements.length > 0) {
                    html += '<div style="display:flex; flex-wrap:wrap; gap:8px; direction:ltr; justify-content:flex-end;">';
                    $.each(escapeElements, function(i, esc) {
                        html += '<span style="background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; padding:4px 10px; border-radius:20px; font-size:11.5px; font-family:monospace; display:inline-block;">' + escapeHtmlAttr(esc) + '</span>';
                    });
                    html += '</div>';
                } else {
                    html += '<div style="text-align:left; color:#94a3b8; font-size:12px;">ندارد</div>';
                }
                html += '</div>'; // end escape block
                
                html += '</div>'; // end container
                
                $details.html(html).fadeIn(200);
            });

            // Resource Activation Management
            var i8ToggleNonce = '<?php echo esc_js($toggle_resource_nonce); ?>';
            var i8CurrentFilter = 'all';
            var i8ToastTimer = null;

            function i8ToPersianDigits(num) {
                var persianDigits = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
                return String(num).replace(/\d/g, function(d) { return persianDigits[d]; });
            }

            function i8ShowResourceToast(msg, isError) {
                var $toast = $('#i8ResourceToast');
                $toast.css('background', isError ? '#b91c1c' : '#1e293b').text(msg).fadeIn(150);
                clearTimeout(i8ToastTimer);
                i8ToastTimer = setTimeout(function() {
                    $toast.fadeOut(200);
                }, 2500);
            }

            function i8ApplyResourceFilters() {
                var query = ($('#i8ResourceSearchInput').val() || '').trim().toLowerCase();
                var visibleCount = 0;

                $('#i8ResourcesGrid .i8-resource-card').each(function() {
                    var $card = $(this);
                    var status = $card.attr('data-status');
                    var searchText = ($card.attr('data-search') || '').toLowerCase();

                    var matchStatus = (i8CurrentFilter === 'all') || (status === i8CurrentFilter);
                    var matchSearch = !query || searchText.indexOf(query) !== -1;

                    if (matchStatus && matchSearch) {
                        $card.show();
                        visibleCount++;
                    } else {
                        $card.hide();
                    }
                });

                $('#i8ResourcesEmptyFilter').toggle(visibleCount === 0);
            }

            function i8UpdateCardVisual($card, isEnabled) {
                $card.toggleClass('is-disabled', !isEnabled);
                $card.attr('data-status', isEnabled ? 'active' : 'disabled');
                $card.find('.i8-resource-toggle-input').prop('checked', isEnabled);
                var $pill = $card.find('.i8-resource-pill');
                if (isEnabled) {
                    $pill.removeClass('disabled').addClass('active').text('فعال');
                } else {
                    $pill.removeClass('active').addClass('disabled').text('غیرفعال');
                }
            }

            function i8UpdateCounterBadge(activeCount, totalCount) {
                $('#i8ResourcesCounterBadge').text(
                    i8ToPersianDigits(activeCount) + ' از ' + i8ToPersianDigits(totalCount) + ' منبع فعال'
                );
            }

            $(document).on('change', '.i8-resource-toggle-input', function() {
                var $input = $(this);
                var $card = $input.closest('.i8-resource-card');
                var resourceId = $input.data('resource-id');
                var isEnabled = $input.is(':checked') ? 1 : 0;

                i8UpdateCardVisual($card, !!isEnabled);
                i8ApplyResourceFilters();

                $.post(ajaxurl, {
                    action: 'i8_toggle_resource_status',
                    nonce: i8ToggleNonce,
                    mode: 'single',
                    resource_id: resourceId,
                    enabled: isEnabled
                }).done(function(res) {
                    if (res && res.success) {
                        i8UpdateCounterBadge(res.data.active_count, res.data.total_count);
                        i8ShowResourceToast(isEnabled ? 'منبع با موفقیت فعال شد.' : 'منبع با موفقیت غیرفعال شد.', false);
                    } else {
                        i8UpdateCardVisual($card, !isEnabled);
                        i8ApplyResourceFilters();
                        i8ShowResourceToast((res && res.data && res.data.message) ? res.data.message : 'خطا در ذخیره تغییر.', true);
                    }
                }).fail(function() {
                    i8UpdateCardVisual($card, !isEnabled);
                    i8ApplyResourceFilters();
                    i8ShowResourceToast('خطا در برقراری ارتباط با سرور.', true);
                });
            });

            $('#i8ResourceSearchInput').on('input', i8ApplyResourceFilters);

            $('.i8-filter-btn[data-filter]').on('click', function() {
                $('.i8-filter-btn[data-filter]').removeClass('active');
                $(this).addClass('active');
                i8CurrentFilter = $(this).data('filter');
                i8ApplyResourceFilters();
            });

            function i8BulkToggleResources(mode) {
                var targetIds = [];
                $('#i8ResourcesGrid .i8-resource-card:visible').each(function() {
                    targetIds.push($(this).data('resource-id'));
                });
                if (targetIds.length === 0) return;

                $.post(ajaxurl, {
                    action: 'i8_toggle_resource_status',
                    nonce: i8ToggleNonce,
                    mode: mode,
                    resource_ids: targetIds
                }).done(function(res) {
                    if (res && res.success) {
                        var isEnable = (mode === 'enable_all');
                        $('#i8ResourcesGrid .i8-resource-card:visible').each(function() {
                            i8UpdateCardVisual($(this), isEnable);
                        });
                        i8UpdateCounterBadge(res.data.active_count, res.data.total_count);
                        i8ApplyResourceFilters();
                        i8ShowResourceToast(isEnable ? 'منابع انتخابی فعال شدند.' : 'منابع انتخابی غیرفعال شدند.', false);
                    } else {
                        i8ShowResourceToast('خطا در به‌روزرسانی گروهی منابع.', true);
                    }
                }).fail(function() {
                    i8ShowResourceToast('خطا در برقراری ارتباط با سرور.', true);
                });
            }

            $('#i8EnableAllResourcesBtn').on('click', function() { i8BulkToggleResources('enable_all'); });
            $('#i8DisableAllResourcesBtn').on('click', function() { i8BulkToggleResources('disable_all'); });

            // Relay PHP download & guide modal
            var i8RelayPhpTemplate = [
                '<' + '?php',
                '// کلید امنیتی دلخواه خودتان (حتماً تغییر دهید)',
                '$SECRET = \'CHANGE_THIS_SECRET_TOKEN\';',
                '',
                'if (!isset($_GET[\'token\']) || $_GET[\'token\'] !== $SECRET) {',
                '    http_response_code(403);',
                '    exit(\'Forbidden\');',
                '}',
                '',
                '$url = isset($_GET[\'url\']) ? trim($_GET[\'url\']) : \'\';',
                'if (!preg_match(\'#^https?://#i\', $url)) {',
                '    http_response_code(400);',
                '    exit(\'Invalid URL\');',
                '}',
                '',
                '$ch = curl_init($url);',
                'curl_setopt_array($ch, array(',
                '    CURLOPT_RETURNTRANSFER => true,',
                '    CURLOPT_FOLLOWLOCATION => true,',
                '    CURLOPT_MAXREDIRS      => 5,',
                '    CURLOPT_CONNECTTIMEOUT => 15,',
                '    CURLOPT_TIMEOUT        => 25,',
                '    CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,',
                '    CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,',
                '    CURLOPT_ENCODING       => \'\',',
                '    CURLOPT_SSL_VERIFYPEER => false,',
                '    CURLOPT_SSL_VERIFYHOST => false,',
                '    CURLOPT_USERAGENT      => \'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36\',',
                '));',
                '$body = curl_exec($ch);',
                '$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);',
                'curl_close($ch);',
                '',
                'http_response_code($code ?: 502);',
                'echo $body;'
            ].join("\n");

            $('#i8RelayCodePreview').text(i8RelayPhpTemplate);

            $('#i8DownloadRelayPhpBtn').on('click', function() {
                var blob = new Blob([i8RelayPhpTemplate], { type: 'application/x-php;charset=utf-8' });
                var url = URL.createObjectURL(blob);
                var a = document.createElement('a');
                a.href = url;
                a.download = 'fetch-relay.php';
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            });

            $('#i8CopyRelayCodeBtn').on('click', function() {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(i8RelayPhpTemplate).then(function() {
                        i8ShowResourceToast('کد fetch-relay.php کپی شد.', false);
                    });
                }
            });

            // Live Proxy & Relay Connection Test
            var i8TestNetworkNonce = '<?php echo esc_js(wp_create_nonce('i8_test_network_nonce')); ?>';
            $('#i8TestNetworkBtn').on('click', function() {
                var $btn = $(this);
                var $box = $('#i8NetworkTestResultBox');
                var proxyVal = $('input[name="i8_fetch_proxy_url"]').val() || '';
                var relayVal = $('textarea[name="i8_fetch_relay_url"]').val() || '';
                var testUrl  = $('#i8NetworkTestTargetUrl').val() || 'https://www.afkarnews.com/feeds/';

                $btn.prop('disabled', true).text('در حال تست...');
                $box.show().html('<span style="color:#475569;">در حال بررسی ارتباط...</span>');

                $.post(ajaxurl, {
                    action: 'i8_test_proxy_relay',
                    nonce: i8TestNetworkNonce,
                    proxy_url: proxyVal,
                    relay_urls: relayVal,
                    test_url: testUrl
                }).done(function(res) {
                    if (res && res.success && res.data && res.data.results) {
                        var html = '<div style="display:flex; flex-direction:column; gap:6px;">';
                        $.each(res.data.results, function(i, item) {
                            var color = item.ok ? '#15803d' : '#b91c1c';
                            var icon  = item.ok ? '✔' : '✖';
                            html += '<div style="color:' + color + '; font-weight:600;">' +
                                    icon + ' ' + $('<div>').text(item.label).html() + ': ' +
                                    '<span style="font-weight:500;">' + $('<div>').text(item.message).html() + '</span>' +
                                    '</div>';
                        });
                        html += '</div>';
                        $box.html(html);
                    } else {
                        var errMsg = (res && res.data && res.data.message) ? res.data.message : 'خطا در اجرای تست.';
                        $box.html('<div style="color:#b91c1c; font-weight:600;">✖ ' + $('<div>').text(errMsg).html() + '</div>');
                    }
                }).fail(function() {
                    $box.html('<div style="color:#b91c1c; font-weight:600;">✖ خطا در برقراری ارتباط AJAX با سرور وردپرس.</div>');
                }).always(function() {
                    $btn.prop('disabled', false).text('تست ارتباط پروکسی / رله');
                });
            });
        });
    </script>
<?php
}

// تابع برای اضافه کردن صفحه تنظیمات
function i8_add_seeting_page_menu() {
    add_submenu_page(
        'publisher_copoilot',
        'تنظیمات دستیار',
        'تنظیمات',
        'manage_options',
        'publisher_copoilot_setting',
        'publisher_copoilot_setting_page_callback'
    );
}
add_action('admin_menu', 'i8_add_seeting_page_menu', 18);