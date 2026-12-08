<?php
// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Hook to register submenu page
add_action('admin_menu', 'i8_add_monitoring_submenu_page', 16);

function i8_add_monitoring_submenu_page()
{
    add_submenu_page(
        'publisher_copoilot',
        'مانیتورینگ منابع',
        'مانیتورینگ منابع',
        'manage_options',
        'publisher-copilot-monitoring',
        'display_monitoring_page'
    );
}

// Admin post action to manually trigger check
add_action('admin_post_i8_manual_check_resource', 'i8_manual_check_resource_handler');

function i8_manual_check_resource_handler()
{
    // Security check
    if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'i8_manual_check_resource')) {
        wp_die(__('درخواست غیرمعتبر.', 'textdomain'));
    }

    if (!current_user_can('manage_options')) {
        wp_die(__('شما دسترسی لازم برای این کار را ندارید.', 'textdomain'));
    }

    $resource_id = isset($_GET['resource_id']) ? intval($_GET['resource_id']) : 0;
    if ($resource_id > 0) {
        // Run test directly
        i8_process_resource_check($resource_id);
    }

    // Redirect back
    wp_redirect(admin_url('admin.php?page=publisher-copilot-monitoring&status=checked'));
    exit;
}

function display_monitoring_page()
{
    if (!function_exists('i8_to_persian_num')) {
        function i8_to_persian_num($number) {
            $english_digits = array('0', '1', '2', '3', '4', '5', '6', '7', '8', '9');
            $persian_digits = array('۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹');
            return str_replace($english_digits, $persian_digits, (string)$number);
        }
    }

    global $wpdb;
    $table_errors = $wpdb->prefix . 'i8_monitoring_errors';
    
    // Fetch all monitoring records
    $errors = $wpdb->get_results("SELECT * FROM $table_errors ORDER BY first_occurrence DESC", ARRAY_A) ?: array();
    
    $active_errors = array();
    $pending_retries = array();
    
    foreach ($errors as $err) {
        if ($err['status'] == 'active_error') {
            $active_errors[] = $err;
        } else {
            $pending_retries[] = $err;
        }
    }
    
    // Toast notifications
    if (isset($_GET['status']) && $_GET['status'] == 'checked') {
        echo '<div class="notice notice-success is-dismissible"><p>بررسی منبع با موفقیت انجام شد.</p></div>';
    } elseif (isset($_GET['status']) && $_GET['status'] == 'enqueued') {
        echo '<div class="notice notice-success is-dismissible"><p>بررسی منابع به صف وظایف پس‌زمینه (Action Scheduler) منتقل شد تا بدون هیچ‌گونه کندی در پنل مدیریت، به مرور در پس‌زمینه اجرا گردد.</p></div>';
    }

    
    // Get all resource details for selection & stats
    $all_resources = get_resources_details() ?: array();
    $active_resources = function_exists('i8_get_active_resources_details') ? (i8_get_active_resources_details() ?: array()) : $all_resources;
    $disabled_ids = function_exists('i8_get_disabled_resource_ids') ? i8_get_disabled_resource_ids() : array();
    $error_resource_ids = array_map(function($e) { return intval($e['resource_id']); }, $errors);
    $monitoring_ajax_nonce = wp_create_nonce('i8_monitoring_ajax_nonce');
    
    ?>
    <link rel="stylesheet" href="<?php echo COP_PLUGIN_URL; ?>/assets/css/feed_list.css">
    <link rel="stylesheet" href="<?php echo COP_PLUGIN_URL; ?>/assets/css/bootstrap.rtl.min.css">
    
    <style>
        .app-container {
            max-width: 100% !important;
            margin: 20px 10px;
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
        .trace-box-terminal {
            background: #0f172a !important;
            color: #38bdf8 !important;
            font-family: monospace;
            font-size: 11.5px !important;
            padding: 16px;
            border-radius: 12px;
            overflow-x: auto;
            max-height: 250px;
            border: 1px solid #1e293b;
            direction: ltr;
            text-align: left;
            margin-top: 8px;
        }
        .details-custom summary {
            cursor: pointer;
            color: #4f46e5;
            font-weight: 600;
            font-size: 13px;
            list-style: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            user-select: none;
            outline: none;
        }
        .details-custom summary::-webkit-details-marker {
            display: none;
        }
        .details-custom[open] summary {
            color: #312e81;
        }
        
        .btn-mon-primary {
            background-color: #eff6ff !important;
            color: #1d4ed8 !important;
            border: 1px solid #bfdbfe !important;
            border-radius: 12px !important;
            padding: 10px 18px !important;
            font-size: 13px !important;
            font-weight: 600 !important;
            transition: all 0.2s ease !important;
            box-shadow: none !important;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .btn-mon-primary:hover {
            background-color: #1d4ed8 !important;
            color: #ffffff !important;
            border-color: #1d4ed8 !important;
            transform: translateY(-1px);
        }
        .btn-mon-primary svg {
            transition: transform 0.2s ease;
        }
        .btn-mon-primary:hover svg {
            transform: scale(1.1);
        }
    </style>

    <div class="app-container">
        <!-- Header -->
        <div class="sticky-header-bar d-flex flex-wrap flex-xl-nowrap align-items-center justify-content-between gap-3 p-3 mb-4 shadow-sm-soft border bg-white rounded-xl" style="position: sticky; top: 32px; z-index: 100;">
            <div class="d-flex align-items-center gap-2 pe-xl-3">
                <div class="radar-container me-2">
                    <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#4f46e5" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="radar-scanner-icon">
                        <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
                        <line x1="8" y1="21" x2="16" y2="21"></line>
                        <line x1="12" y1="17" x2="12" y2="21"></line>
                    </svg>
                    <span class="radar-pulse-ring"></span>
                </div>
                <div>
                    <span class="fs-5 fw-bolder text-slate-800" style="white-space: nowrap;">مانیتورینگ و پایش خودکار منابع</span>
                    <div class="text-slate-500" style="font-size: 12px; margin-top: 2px;">بررسی زنده و ۲۴ ساعته فیدهای RSS و سلکتورهای استخراج محتوا</div>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2 flex-wrap">
                <?php if (!empty($errors)): ?>
                    <button type="button" id="i8ClearAllMonitoringLogsBtn" class="btn" style="background:#fef2f2; color:#b91c1c; border:1px solid #fecaca; border-radius:12px; padding:10px 16px; font-size:13px; font-weight:600; display:inline-flex; align-items:center; gap:6px;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                            <polyline points="3 6 5 6 21 6"></polyline>
                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                        </svg>
                        پاک‌سازی همه گزارش‌ها
                    </button>
                <?php endif; ?>
                <button type="button" id="i8RunAllMonitoringBtn" class="btn btn-mon-primary">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16">
                        <path d="M5.52.359A.5.5 0 0 1 6 0h4a.5.5 0 0 1 .474.658L8.694 6H12.5a.5.5 0 0 1 .395.807l-7 9a.5.5 0 0 1-.873-.454L6.823 9.5H3.5a.5.5 0 0 1-.48-.641l2.5-8.5z"/>
                    </svg>
                    اجرای مانیتورینگ بر روی تمام منابع فعال
                </button>
            </div>
        </div>

        <!-- Stats Grid -->
        <div class="row g-3 mb-4">
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card-custom d-flex align-items-center gap-3">
                    <div class="i8-stat-icon d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; border-radius: 12px; background: rgba(79, 70, 229, 0.1); color: #4f46e5;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M4 11a9 9 0 0 1 9 9" />
                            <path d="M4 4a16 16 0 0 1 16 16" />
                            <circle cx="5" cy="19" r="1" />
                        </svg>
                    </div>
                    <div class="d-flex flex-column">
                        <span class="text-slate-500" style="font-size: 13px; font-weight: 500;">کل منابع فعال</span>
                        <span class="text-slate-800 fw-bolder mt-1" style="font-size: 18px;"><?php echo i8_to_persian_num(count($active_resources)); ?> از <?php echo i8_to_persian_num(count($all_resources)); ?> منبع</span>
                    </div>
                </div>
            </div>
            
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card-custom d-flex align-items-center gap-3">
                    <div class="i8-stat-icon d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; border-radius: 12px; background: rgba(239, 68, 68, 0.1); color: #ef4444;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                            <line x1="12" y1="9" x2="12" y2="13" />
                            <line x1="12" y1="17" x2="12.01" y2="17" />
                        </svg>
                    </div>
                    <div class="d-flex flex-column">
                        <span class="text-slate-500" style="font-size: 13px; font-weight: 500;">خطاهای فعال (دائمی)</span>
                        <span class="text-slate-800 fw-bolder mt-1" style="font-size: 18px;"><?php echo i8_to_persian_num(count($active_errors)); ?> مورد</span>
                    </div>
                </div>
            </div>
            
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card-custom d-flex align-items-center gap-3">
                    <div class="i8-stat-icon d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; border-radius: 12px; background: rgba(245, 158, 11, 0.1); color: #f59e0b;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10" />
                            <polyline points="12 6 12 12 16 14" />
                        </svg>
                    </div>
                    <div class="d-flex flex-column">
                        <span class="text-slate-500" style="font-size: 13px; font-weight: 500;">در حال بررسی مجدد</span>
                        <span class="text-slate-800 fw-bolder mt-1" style="font-size: 18px;"><?php echo i8_to_persian_num(count($pending_retries)); ?> مورد</span>
                    </div>
                </div>
            </div>
            
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card-custom d-flex align-items-center gap-3">
                    <div class="i8-stat-icon d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; border-radius: 12px; background: rgba(16, 185, 129, 0.1); color: #10b981;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
                            <path d="m9 11 2 2 4-4" />
                        </svg>
                    </div>
                    <div class="d-flex flex-column">
                        <span class="text-slate-500" style="font-size: 13px; font-weight: 500;">منابع بدون خطا</span>
                        <span class="text-slate-800 fw-bolder mt-1" style="font-size: 18px;"><?php echo i8_to_persian_num(max(0, count($all_resources) - count($active_errors))); ?> منبع</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Live Monitoring Progress Box -->
        <div id="i8MonitoringProgressBox" class="stat-card-custom mb-4" style="display: none; border-color: #bfdbfe; background: #eff6ff;">
            <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                <span id="i8MonitoringProgressText" class="fw-bold text-slate-800" style="font-size: 13.5px;">در حال آماده‌سازی...</span>
                <span id="i8MonitoringProgressCount" class="badge bg-primary" style="font-size: 12px;">۰ / ۰</span>
            </div>
            <div style="width: 100%; height: 10px; background: #dbeafe; border-radius: 999px; overflow: hidden;">
                <div id="i8MonitoringProgressBar" style="width: 0%; height: 100%; background: #2563eb; transition: width 0.25s ease;"></div>
            </div>
            <div id="i8MonitoringLiveLog" class="mt-2 text-slate-600" style="font-size: 12px;"></div>
        </div>

        <!-- Selective Resource Testing Panel -->
        <div class="stat-card-custom mb-4">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                <div>
                    <h3 class="m-0 fw-bolder text-slate-800" style="font-size: 15px;">تست تکی یا چندتایی منابع</h3>
                    <div class="text-slate-500" style="font-size: 12px; margin-top: 2px;">یک یا چند منبع را انتخاب کنید تا بلافاصله فید RSS، وضعیت HTTP و سلکتورهای آن‌ها بررسی شود.</div>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button type="button" id="i8SelectAllMonResBtn" class="btn btn-sm" style="background:#f1f5f9; border:1px solid #cbd5e1; color:#334155; font-size:12px; font-weight:600; border-radius:8px;">انتخاب همه</button>
                    <button type="button" id="i8DeselectAllMonResBtn" class="btn btn-sm" style="background:#f1f5f9; border:1px solid #cbd5e1; color:#334155; font-size:12px; font-weight:600; border-radius:8px;">لغو انتخاب</button>
                    <button type="button" id="i8RunSelectedMonitoringBtn" class="btn btn-mon-primary" style="padding: 7px 14px !important; font-size: 12.5px !important;">
                        تست منابع انتخاب‌شده (<span id="i8SelectedResCount">۰</span>)
                    </button>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <input type="text" id="i8MonSearchInput" placeholder="جستجوی منبع..." style="min-width: 220px; max-width: 300px; padding: 6px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; background: #f8fafc;">
                <select id="i8MonStatusFilter" style="padding: 6px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; background: #f8fafc;">
                    <option value="all">همه منابع</option>
                    <option value="active">فقط منابع فعال</option>
                    <option value="error">فقط منابع دارای خطا</option>
                </select>
            </div>

            <div id="i8MonResourcesList" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 8px; max-height: 220px; overflow-y: auto; padding: 4px;">
                <?php foreach ($all_resources as $res):
                    $rid = intval($res->resource_id);
                    $is_disabled_res = in_array($rid, $disabled_ids, true);
                    $has_err_res = in_array($rid, $error_resource_ids, true);
                    $rtitle = !empty($res->resource_title) ? $res->resource_title : ('منبع #' . $rid);
                ?>
                    <label class="i8-mon-res-item d-flex align-items-center gap-2 p-2 rounded border"
                           data-title="<?php echo esc_attr(function_exists('mb_strtolower') ? mb_strtolower($rtitle) : strtolower($rtitle)); ?>"
                           data-active="<?php echo $is_disabled_res ? '0' : '1'; ?>"
                           data-error="<?php echo $has_err_res ? '1' : '0'; ?>"
                           style="cursor: pointer; background: <?php echo $has_err_res ? '#fef2f2' : ($is_disabled_res ? '#f8fafc' : '#ffffff'); ?>; border-color: <?php echo $has_err_res ? '#fecaca' : '#e2e8f0'; ?>; font-size: 12.5px; margin: 0;">
                        <input type="checkbox" class="i8-mon-res-checkbox" value="<?php echo esc_attr($rid); ?>" data-name="<?php echo esc_attr($rtitle); ?>" style="margin: 0;">
                        <span class="text-truncate flex-grow-1 fw-semibold text-slate-700" title="<?php echo esc_attr($rtitle); ?>"><?php echo esc_html($rtitle); ?></span>
                        <?php if ($is_disabled_res): ?>
                            <span style="font-size:10px; background:#e2e8f0; color:#475569; padding:1px 6px; border-radius:999px;">غیرفعال</span>
                        <?php elseif ($has_err_res): ?>
                            <span style="font-size:10px; background:#fee2e2; color:#dc2626; padding:1px 6px; border-radius:999px;">خطا</span>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Active Errors Card -->
        <div class="mb-4">
            <h2 class="text-slate-800 fw-bolder fs-5 mb-3 d-flex align-items-center gap-2">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                    <line x1="12" y1="9" x2="12" y2="13" />
                    <line x1="12" y1="17" x2="12.01" y2="17" />
                </svg>
                خطاهای فعال گزارش‌شده در منابع
            </h2>
            
            <div class="table-body">
                <?php if (!empty($active_errors)): ?>
                    <?php foreach ($active_errors as $err): 
                        $date_display = $err['first_occurrence'];
                        if (class_exists('i8_jDateTime')) {
                            $jdate = new i8_jDateTime(true, true, 'Asia/Tehran');
                            $tz = wp_timezone();
                            $tz_name = $tz ? $tz->getName() : 'Asia/Tehran';
                            $timestamp = strtotime($err['first_occurrence'] . ' ' . $tz_name);
                            if ($timestamp) {
                                $date_display = $jdate->date('Y/m/d H:i:s', $timestamp);
                            }
                        }
                    ?>
                        <div class="table-item d-flex flex-column gap-3">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                                <div class="d-flex align-items-center gap-3 flex-grow-1 min-w-0">
                                    <div style="width: 4px; height: 50px; background-color: #ef4444; border-radius: 4px; flex-shrink: 0;"></div>
                                    
                                    <div class="d-flex flex-column gap-2 min-w-0">
                                        <div class="d-flex align-items-center gap-2 flex-wrap">
                                            <span class="fs-6 fw-bold text-slate-800"><?php echo esc_html($err['resource_name']); ?></span>
                                            <span class="badge-status-draft" style="background-color: #fee2e2; color: #dc2626; border-color: #fca5a5; font-size: 11px; padding: 3px 8px; font-weight: bold;"><?php echo esc_html($err['error_type']); ?></span>
                                            
                                            <span class="badge-status-published" style="background-color: #f0fdf4; color: #15803d; border-color: #bbf7d0; font-size: 11px; padding: 3px 8px;" title="منبع برای پاک شدن خودکار از جدول خطاها، نیاز به ۲ تست موفقیت‌آمیز متوالی دارد.">
                                                موفقیت پیاپی: <?php echo i8_to_persian_num(intval($err['consecutive_success_count'])); ?> / ۲
                                            </span>
                                        </div>
                                        
                                        <div class="text-slate-600 fw-medium" style="font-size: 13.5px;"><?php echo esc_html($err['error_message']); ?></div>
                                        
                                        <div class="d-flex align-items-center gap-1 text-slate-400" style="font-size: 12px;">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="me-1">
                                                <circle cx="12" cy="12" r="10" />
                                                <polyline points="12 6 12 12 16 14" />
                                            </svg>
                                            <span>تاریخ وقوع:</span>
                                            <span style="direction: ltr;"><?php echo esc_html($date_display); ?></span>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Actions -->
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <?php if (!empty($err['stack_trace'])): ?>
                                        <button type="button" class="btn toggle-trace-btn d-flex align-items-center gap-2" data-target="trace-<?php echo esc_attr($err['resource_id']); ?>" style="border-radius: 10px; font-size: 12px; font-weight: bold; background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; padding: 8px 14px; transition: all 0.2s ease; outline: none; box-shadow: none;">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <circle cx="12" cy="12" r="10"/>
                                                <line x1="12" y1="16" x2="12" y2="12"/>
                                                <line x1="12" y1="8" x2="12.01" y2="8"/>
                                            </svg>
                                            مشاهده جزئیات خطا
                                        </button>
                                    <?php endif; ?>
                                    
                                    <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=i8_manual_check_resource&resource_id=' . $err['resource_id']), 'i8_manual_check_resource'); ?>" class="btn d-flex align-items-center gap-2" style="border-radius: 10px; font-size: 12px; font-weight: bold; background-color: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 8px 14px; transition: all 0.2s ease;">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M23 4v6h-6"></path>
                                            <path d="M20.49 15a10 10 0 1 1-2.12-9.36L23 10"></path>
                                        </svg>
                                        بررسی مجدد
                                    </a>

                                    <button type="button" class="btn i8-delete-monitoring-err-btn d-flex align-items-center gap-1" data-resource-id="<?php echo esc_attr($err['resource_id']); ?>" style="border-radius: 10px; font-size: 12px; font-weight: bold; background-color: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; padding: 8px 12px;">
                                        حذف
                                    </button>
                                </div>
                            </div>

                            <!-- Full Width Stack Trace Box -->
                            <?php if (!empty($err['stack_trace'])): ?>
                                <div id="trace-<?php echo esc_attr($err['resource_id']); ?>" style="display: none; border-top: 1px solid var(--tw-slate-200); padding-top: 10px;">
                                    <pre class="trace-box-terminal"><?php echo esc_html($err['stack_trace']); ?></pre>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="text-center py-5 bg-white border rounded-xl shadow-sm-soft">
                        <div style="font-size: 48px; margin-bottom: 12px;">💚</div>
                        <h3 class="fw-bold text-slate-800 fs-5">هیچ خطای فعالی در منابع خبری گزارش نشده است!</h3>
                        <p class="text-slate-500 mb-0 mt-2">تمامی سلکتورها و اتصالات منابع خبری به درستی کار می‌کنند.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Pending Retries Section -->
        <?php if (!empty($pending_retries)): ?>
            <div class="mt-5 mb-4">
                <h2 class="text-slate-800 fw-bolder fs-5 mb-3 d-flex align-items-center gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10" />
                        <polyline points="12 6 12 12 16 14" />
                    </svg>
                    بررسی‌های موقت در حال تکرار (تشخیص خطاهای مقطعی)
                </h2>
                <p class="text-slate-500" style="font-size: 13px; margin-bottom: 20px;">
                    این منابع اخیراً با خطا مواجه شده‌اند اما برای اطمینان از عدم مقطعی بودن خطا، تا ۳ بار در فواصل ۱۰ دقیقه‌ای تست خواهند شد.
                </p>
                <div class="table-body">
                    <?php foreach ($pending_retries as $err): 
                        $date_display = $err['last_checked'];
                        if (class_exists('i8_jDateTime')) {
                            $jdate = new i8_jDateTime(true, true, 'Asia/Tehran');
                            $tz = wp_timezone();
                            $tz_name = $tz ? $tz->getName() : 'Asia/Tehran';
                            $timestamp = strtotime($err['last_checked'] . ' ' . $tz_name);
                            if ($timestamp) {
                                $date_display = $jdate->date('Y/m/d H:i:s', $timestamp);
                            }
                        }
                    ?>
                        <div class="table-item d-flex flex-wrap align-items-center justify-content-between gap-3">
                            <div class="d-flex align-items-center gap-3 flex-grow-1 min-w-0">
                                <div style="width: 4px; height: 50px; background-color: #f59e0b; border-radius: 4px; flex-shrink: 0;"></div>
                                
                                <div class="d-flex flex-column gap-2 min-w-0">
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <span class="fs-6 fw-bold text-slate-800"><?php echo esc_html($err['resource_name']); ?></span>
                                        <span class="badge-status-draft" style="background-color: #fffbeb; color: #d97706; border-color: #fef08a; font-size: 11px; padding: 3px 8px; font-weight: bold;"><?php echo esc_html($err['error_type']); ?></span>
                                        <span class="badge-status-published" style="background-color: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; font-size: 11px; padding: 3px 8px;">
                                            تعداد تلاش: <?php echo i8_to_persian_num(intval($err['retry_count'])); ?> / ۳
                                        </span>
                                    </div>
                                    <div class="text-slate-600 fw-medium" style="font-size: 13.5px;"><?php echo esc_html($err['error_message']); ?></div>
                                    <div class="d-flex align-items-center gap-1 text-slate-400" style="font-size: 12px;">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="me-1">
                                            <circle cx="12" cy="12" r="10" />
                                            <polyline points="12 6 12 12 16 14" />
                                        </svg>
                                        <span>آخرین بررسی:</span>
                                        <span style="direction: ltr;"><?php echo esc_html($date_display); ?></span>
                                    </div>
                                </div>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=i8_manual_check_resource&resource_id=' . $err['resource_id']), 'i8_manual_check_resource'); ?>" class="btn d-flex align-items-center gap-2" style="border-radius: 10px; font-size: 12px; font-weight: bold; background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; padding: 8px 14px; transition: all 0.2s ease;">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M23 4v6h-6"></path>
                                        <path d="M20.49 15a10 10 0 1 1-2.12-9.36L23 10"></path>
                                    </svg>
                                    بررسی آنی
                                </a>
                                <button type="button" class="btn i8-delete-monitoring-err-btn d-flex align-items-center gap-1" data-resource-id="<?php echo esc_attr($err['resource_id']); ?>" style="border-radius: 10px; font-size: 12px; font-weight: bold; background-color: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; padding: 8px 12px;">
                                    حذف
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <script>
        jQuery(document).ready(function ($) {
            var i8MonNonce = '<?php echo esc_js($monitoring_ajax_nonce); ?>';
            var i8ActiveResourceList = <?php echo json_encode(array_map(function($r) {
                return array(
                    'id' => intval($r->resource_id),
                    'name' => !empty($r->resource_title) ? $r->resource_title : ('منبع #' . intval($r->resource_id)),
                );
            }, $active_resources), JSON_UNESCAPED_UNICODE); ?>;
            var i8IsRunningTest = false;

            function i8ToPersian(n) {
                var digits = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
                return String(n).replace(/\d/g, function(d) { return digits[d]; });
            }

            $('.toggle-trace-btn').on('click', function(e) {
                e.preventDefault();
                var targetId = $(this).data('target');
                $('#' + targetId).slideToggle(200);
            });

            function updateSelectedCount() {
                var count = $('.i8-mon-res-checkbox:checked').length;
                $('#i8SelectedResCount').text(i8ToPersian(count));
            }
            $(document).on('change', '.i8-mon-res-checkbox', updateSelectedCount);

            function filterMonResources() {
                var q = ($('#i8MonSearchInput').val() || '').trim().toLowerCase();
                var st = $('#i8MonStatusFilter').val();

                $('.i8-mon-res-item').each(function() {
                    var $el = $(this);
                    var title = ($el.attr('data-title') || '').toLowerCase();
                    var isActive = $el.attr('data-active') === '1';
                    var hasErr = $el.attr('data-error') === '1';

                    var matchQ = !q || title.indexOf(q) !== -1;
                    var matchSt = (st === 'all') || (st === 'active' && isActive) || (st === 'error' && hasErr);
                    $el.toggle(matchQ && matchSt);
                });
            }
            $('#i8MonSearchInput').on('input', filterMonResources);
            $('#i8MonStatusFilter').on('change', filterMonResources);

            $('#i8SelectAllMonResBtn').on('click', function() {
                $('.i8-mon-res-item:visible .i8-mon-res-checkbox').prop('checked', true);
                updateSelectedCount();
            });
            $('#i8DeselectAllMonResBtn').on('click', function() {
                $('.i8-mon-res-item:visible .i8-mon-res-checkbox').prop('checked', false);
                updateSelectedCount();
            });

            function runMonitoringQueue(items) {
                if (i8IsRunningTest) return;
                if (!items || items.length === 0) {
                    alert('هیچ منبعی برای تست انتخاب نشده است.');
                    return;
                }

                i8IsRunningTest = true;
                $('#i8RunAllMonitoringBtn, #i8RunSelectedMonitoringBtn').prop('disabled', true);
                $('#i8MonitoringProgressBox').slideDown(200);
                $('#i8MonitoringLiveLog').html('');

                var total = items.length;
                var idx = 0;
                var okCount = 0;
                var errCount = 0;

                function next() {
                    if (idx >= total) {
                        $('#i8MonitoringProgressBar').css('width', '100%');
                        $('#i8MonitoringProgressText').text('تست کامل شد! (' + i8ToPersian(okCount) + ' سالم، ' + i8ToPersian(errCount) + ' خطا) — در حال بارگذاری نتایج...');
                        setTimeout(function() {
                            window.location.href = '<?php echo esc_url(admin_url('admin.php?page=publisher-copilot-monitoring&status=checked')); ?>';
                        }, 900);
                        return;
                    }

                    var item = items[idx];
                    var pct = Math.round((idx / total) * 100);
                    $('#i8MonitoringProgressBar').css('width', pct + '%');
                    $('#i8MonitoringProgressCount').text(i8ToPersian(idx + 1) + ' / ' + i8ToPersian(total));
                    $('#i8MonitoringProgressText').text('در حال بررسی: ' + item.name + ' ...');

                    $.post(ajaxurl, {
                        action: 'i8_ajax_test_resource',
                        nonce: i8MonNonce,
                        resource_id: item.id
                    }).done(function(res) {
                        if (res && res.success && res.data) {
                            if (res.data.status === 'ok') {
                                okCount++;
                                $('#i8MonitoringLiveLog').prepend('<div style="color:#15803d;">✔ ' + $('<div>').text(item.name).html() + ' — سالم</div>');
                            } else {
                                errCount++;
                                $('#i8MonitoringLiveLog').prepend('<div style="color:#b91c1c;">✖ ' + $('<div>').text(item.name).html() + ' — ' + $('<div>').text(res.data.error_message || 'خطا').html() + '</div>');
                            }
                        } else {
                            errCount++;
                            $('#i8MonitoringLiveLog').prepend('<div style="color:#b91c1c;">✖ ' + $('<div>').text(item.name).html() + ' — خطا در پاسخ سرور</div>');
                        }
                    }).fail(function() {
                        errCount++;
                        $('#i8MonitoringLiveLog').prepend('<div style="color:#b91c1c;">✖ ' + $('<div>').text(item.name).html() + ' — خطای ارتباط AJAX</div>');
                    }).always(function() {
                        idx++;
                        next();
                    });
                }

                next();
            }

            $('#i8RunAllMonitoringBtn').on('click', function() {
                runMonitoringQueue(i8ActiveResourceList);
            });

            $('#i8RunSelectedMonitoringBtn').on('click', function() {
                var selected = [];
                $('.i8-mon-res-checkbox:checked').each(function() {
                    selected.push({
                        id: parseInt($(this).val(), 10),
                        name: $(this).data('name')
                    });
                });
                runMonitoringQueue(selected);
            });

            $(document).on('click', '.i8-delete-monitoring-err-btn', function() {
                var $btn = $(this);
                var resourceId = $btn.data('resource-id');
                $btn.prop('disabled', true);

                $.post(ajaxurl, {
                    action: 'i8_delete_monitoring_error',
                    nonce: i8MonNonce,
                    mode: 'single',
                    resource_id: resourceId
                }).done(function(res) {
                    if (res && res.success) {
                        $btn.closest('.table-item').fadeOut(200, function() { $(this).remove(); });
                    } else {
                        alert('خطا در حذف گزارش.');
                        $btn.prop('disabled', false);
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور.');
                    $btn.prop('disabled', false);
                });
            });

            $('#i8ClearAllMonitoringLogsBtn').on('click', function() {
                if (!confirm('آیا از پاک‌سازی تمام گزارش‌های خطای مانیتورینگ مطمئن هستید؟')) {
                    return;
                }
                var $btn = $(this);
                $btn.prop('disabled', true);

                $.post(ajaxurl, {
                    action: 'i8_delete_monitoring_error',
                    nonce: i8MonNonce,
                    mode: 'all'
                }).done(function(res) {
                    if (res && res.success) {
                        window.location.reload();
                    } else {
                        alert('خطا در پاک‌سازی گزارش‌ها.');
                        $btn.prop('disabled', false);
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور.');
                    $btn.prop('disabled', false);
                });
            });
        });
    </script>
    <?php
}

// Add manual check all action handler
add_action('admin_post_i8_manual_trigger_all_monitoring', 'i8_manual_trigger_all_monitoring_handler');
function i8_manual_trigger_all_monitoring_handler()
{
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'i8_manual_trigger_all_monitoring')) {
        wp_die(__('درخواست غیرمعتبر.', 'textdomain'));
    }

    if (!current_user_can('manage_options')) {
        wp_die(__('شما دسترسی لازم برای این کار را ندارید.', 'textdomain'));
    }

    i8_run_daily_monitoring();

    wp_redirect(admin_url('admin.php?page=publisher-copilot-monitoring&status=enqueued'));
    exit;
}

