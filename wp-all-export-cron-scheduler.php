<?php
/**
 * Plugin Name:       WP All Export Cron Scheduler
 * Plugin URI:        https://webikon.sk/
 * Description:       Cron scheduler for WP All Export plugin.
 * Version:           1.2.0
 * Requires at least: 5.3
 * Requires PHP:      7.2
 * Author:            Webikon
 * Author URI:        https://webikon.sk/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-all-export-cron-scheduler
 * Domain Path:       /languages
 *
 * WP All Export Cron Scheduler is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * any later version.
 *
 * WP All Export Cron Scheduler is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with WP All Export Cron Scheduler. If not, see https://www.gnu.org/licenses/gpl-2.0.html.
 */

// Security
defined('ABSPATH') or exit;

// Global constants
define('WPAE_CRSCH_VERSION', '1.2.0');
define('WPAE_CRSCH_DIR', plugin_dir_path(__FILE__));
define('WPAE_CRSCH_URL', plugin_dir_url(__FILE__));
define('WPAE_CRSCH_TD', 'wp-all-export-cron-scheduler');
define('WPAE_CRSCH_PREFIX', 'wpaecrsch_');

/**
 * Activate the plugin.
 */
register_activation_hook(__FILE__, function () {
    // Check if WP All Export plugin is installed and activated
    if (!is_plugin_active('wp-all-export-pro/wp-all-export-pro.php') || 
        !class_exists('PMXE_Plugin') || 
        !class_exists('PMXE_Export_Record')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            'This plugin requires WP All Export Pro plugin to be installed and activated with all required classes. ' .
            '<br><a href="' . admin_url('plugins.php') . '">&laquo; Return to plugins</a>'
        );
    }

    // Move events left under the old hook names first (the plugin wasn't loaded on init of this request); if that
    // fails, a later request retries and the monitor adds what's missing
    if (Webikon\WpAllExport\Scheduler\CronJobs::upgrade()) {
        // Add cron jobs
        Webikon\WpAllExport\Scheduler\CronJobs::add();
    }

    // Register uninstall hook
    register_uninstall_hook(__FILE__, 'wpae_crsch_uninstall_hook');
});

/**
 * Deactivation hook.
 */
register_deactivation_hook(__FILE__, function () {
    // All export events, also when WP All Export is already deactivated or an export was removed from the settings
    Webikon\WpAllExport\Scheduler\CronJobs::removeAll();

    // All variants, also the monitor event of version 1 without arguments
    wp_unschedule_hook(Webikon\WpAllExport\Scheduler\CronJobs::MONITOR_HOOK);

    // Check the hook names again after a reactivation, in case an older version ran in between
    delete_option(Webikon\WpAllExport\Scheduler\CronJobs::STATE_OPTION);
});

/**
 * Uninstall plugin.
 */
function wpae_crsch_uninstall_hook() {
    Webikon\WpAllExport\Scheduler\CronJobs::removeAll();

    // All variants, also the monitor event of version 1 without arguments
    wp_unschedule_hook(Webikon\WpAllExport\Scheduler\CronJobs::MONITOR_HOOK);

    delete_option('wpae_cron_scheduler_exports');
    delete_option(Webikon\WpAllExport\Scheduler\CronJobs::STATE_OPTION);
}

// Includes
require_once 'inc' . DIRECTORY_SEPARATOR . 'AdminSettings.php';
require_once 'inc' . DIRECTORY_SEPARATOR . 'WPAE.php';
require_once 'inc' . DIRECTORY_SEPARATOR . 'CronJobs.php';

/**
 * Load translations, before anything below translates a string on init.
 */
add_action('init', function () {
    load_plugin_textdomain(WPAE_CRSCH_TD, false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 0);

/**
 * Plugin setup
 */
add_action('init', function () {
    // Manual add/remove of the cron events, for administrators only (anyone could open these URLs)
    if (current_user_can('manage_options')) {
        // Cron jobs define/add
        if (isset($_GET['add-wpae-cron-events'])) {
            Webikon\WpAllExport\Scheduler\CronJobs::add();
        }

        // Remove cron jobs
        if (isset($_GET['remove-wpae-cron-events'])) {
            Webikon\WpAllExport\Scheduler\CronJobs::remove();
        }
    }

    /**
     * Admin assets
     */
    add_action('admin_enqueue_scripts', function ($hook) {
        if ($hook != 'settings_page_wpae-cron-scheduler') {
            return;
        }

        wp_enqueue_style('wpae_crsch_admin', WPAE_CRSCH_URL . 'assets/css/wpae-crsch-admin.css', [], WPAE_CRSCH_VERSION);
        wp_enqueue_script('wpae_crsch_admin', WPAE_CRSCH_URL . 'assets/js/wpae-crsch-admin.js', ['jquery'], WPAE_CRSCH_VERSION);
    });
});

/**
 * Define cron jobs for automated exports.
 *
 * On every request, not only in wp-cron.php or WP-CLI: with ALTERNATE_WP_CRON, WP-Cron runs inside regular requests,
 * and before WordPress 5.7 it does so on init priority 10, hence priority 0. The hook names are derived from the
 * export IDs in the autoloaded settings, so this needs no database query.
 */
add_action('init', function () {
    // Move events from the old name-based hooks to the ID-based ones. Until that has worked (e.g. the database
    // refused the write), no export callbacks: the events may still be under their old names.
    if (Webikon\WpAllExport\Scheduler\CronJobs::upgrade()) {
        Webikon\WpAllExport\Scheduler\CronJobs::registerHooks();
    }
}, 0);

/**
 * Add more cron schedules.
 */
add_filter('cron_schedules', function ($schedules) {
    $schedules['wpae_crsch_every_5_minutes'] = array(
        'interval' => MINUTE_IN_SECONDS * 5,
        'display'  => __('Every 5 minutes', WPAE_CRSCH_TD),
    );
    $schedules['wpae_crsch_every_15_minutes'] = array(
        'interval' => MINUTE_IN_SECONDS * 15,
        'display'  => __('Every 15 minutes', WPAE_CRSCH_TD),
    );

    return $schedules;
});

/**
 * Define and add cron jobs after add setting "wpae_cron_scheduler_exports"
 */
add_action('add_option_wpae_cron_scheduler_exports', function ($option_name, $option_value) {
    Webikon\WpAllExport\Scheduler\CronJobs::remove();
    // Events were cached on init with the old settings; reload them so the new ones get scheduled
    Webikon\WpAllExport\Scheduler\CronJobs::resetEvents();
    Webikon\WpAllExport\Scheduler\CronJobs::add();
}, 10, 2);

/**
 * Define and add cron jobs after update setting "wpae_cron_scheduler_exports"
 */
add_action('update_option_wpae_cron_scheduler_exports', function ($old_value, $new_value, $option_name) {
    // Remove the events of the previous settings, including exports that are no longer in them
    Webikon\WpAllExport\Scheduler\CronJobs::remove(Webikon\WpAllExport\Scheduler\CronJobs::buildEvents($old_value));
    // Events were cached on init with the old settings; reload them so the new ones get scheduled
    Webikon\WpAllExport\Scheduler\CronJobs::resetEvents();
    Webikon\WpAllExport\Scheduler\CronJobs::add();
}, 10, 3);

/**
 * Fixed-time triggers are stored as UTC timestamps: recompute them when the site timezone changes.
 */
add_action('update_option_timezone_string', ['\Webikon\WpAllExport\Scheduler\CronJobs', 'rescheduleTriggerTimes']);
add_action('update_option_gmt_offset', function () {
    // The offset is only used when no named timezone is set
    if (!get_option('timezone_string')) {
        Webikon\WpAllExport\Scheduler\CronJobs::rescheduleTriggerTimes();
    }
});

/**
 * Get exports list helper
 *
 * @return array
 */
function wpae_crsch_get_exports_list()
{
    return get_option('wpae_cron_scheduler_exports');
}

// Hook the monitoring function
add_action(Webikon\WpAllExport\Scheduler\CronJobs::MONITOR_HOOK, ['\Webikon\WpAllExport\Scheduler\CronJobs', 'monitorCronJobs']);
