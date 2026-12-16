<?php

namespace Webikon\WpAllExport\Scheduler;

class AdminSettings
{
    public function __construct()
    {
        add_action('admin_menu', [$this, 'addAdminSubpage']);
        add_action('admin_init', [$this, 'registerSettings']);
    }

    /**
     * Add admin settings subpage
     */
    public function addAdminSubpage()
    {
        add_submenu_page(
            'options-general.php', // Parent slug
            __('WPAE Cron Scheduler', WPAE_CRSCH_TD), // Page title
            __('WPAE Cron Scheduler', WPAE_CRSCH_TD), // Menu title
            'manage_options', // Capability
            'wpae-cron-scheduler', // Menu slug
            [$this, 'adminSubpageCallback'] // Callback function
        );
    }

    /**
     * Admin settings callback
     */
    public function adminSubpageCallback()
    {
        ?>

        <div class="wrap">
            <h1><?php _e('WPAE Cron Scheduler', WPAE_CRSCH_TD) ?></h1>

            <form action='options.php' method='post'>
                <?php
                    settings_fields('wpae_crsch_settings');
                    do_settings_sections('wpae_crsch_settings');
                    submit_button();
                ?>
            </form>
        </div>

        <?php
    }

    /**
     * Register settings and sections
     */
    public function registerSettings()
    {
        // Register setting
        register_setting('wpae_crsch_settings', 'wpae_cron_scheduler_exports', [
            'sanitize_callback' => [$this, 'checkNextRuns'],
        ]);

        // Settings section
        add_settings_section(
            'wpae_crsch_section',
            __('Exports list', WPAE_CRSCH_TD),
            [$this, 'registerSettingsCallback'],
            'wpae_crsch_settings'
        );
    }

    /**
     * Labels of the processing and trigger fields of an export.
     *
     * @return array<string, array{next_run: string, recurrence: string}>
     */
    private static function eventTypeLabels()
    {
        return [
            'processing' => [
                'next_run' => __('Processing next run', WPAE_CRSCH_TD),
                'recurrence' => __('Processing recurrence', WPAE_CRSCH_TD),
            ],
            'trigger' => [
                'next_run' => __('Trigger next run', WPAE_CRSCH_TD),
                'recurrence' => __('Trigger recurrence', WPAE_CRSCH_TD),
            ],
        ];
    }

    /**
     * Warn about "Next run" values the scheduler can't read: their events aren't scheduled. The value is saved
     * as entered, so it can be corrected.
     *
     * @param mixed $value
     * @return mixed
     */
    public function checkNextRuns($value)
    {
        // WordPress sanitizes a new option twice (update_option(), then add_option()): warn once
        static $warned = [];

        if (!is_array($value)) {
            return $value;
        }

        $labels = self::eventTypeLabels();
        $found = false;

        foreach ($value as $export) {
            if (!is_array($export) || empty($export['id'])) {
                continue;
            }

            foreach ($labels as $type => $type_labels) {
                $next_run = isset($export[$type]['next_run']) ? (string) $export[$type]['next_run'] : '';

                if (CronJobs::parseNextRun($next_run) !== false) {
                    continue;
                }

                $found = true;
                $code = 'wpaecrsch_next_run_' . (int) $export['id'] . '_' . $type;

                if (isset($warned[$code])) {
                    continue;
                }

                $warned[$code] = true;

                add_settings_error('wpae_cron_scheduler_exports', $code, sprintf(
                    /* translators: 1: field label, e.g. "Trigger next run", 2: export ID, 3: the entered value */
                    __('%1$s of export #%2$d can\'t be read: "%3$s". It isn\'t scheduled until you correct it.', WPAE_CRSCH_TD),
                    esc_html($type_labels['next_run']),
                    (int) $export['id'],
                    esc_html($next_run)
                ), 'warning');
            }
        }

        // With a notice of its own, WordPress leaves out "Settings saved."
        if ($found && !isset($warned['settings_updated'])) {
            $warned['settings_updated'] = true;
            add_settings_error('general', 'settings_updated', __('Settings saved.'), 'success');
        }

        return $value;
    }

    /**
     * Register settings callback
     */
    public function registerSettingsCallback()
    {
        $exports = get_option('wpae_cron_scheduler_exports') ?: [''];

        $wpae_exports = WPAE::getExports();
        $is_woocommerce_active = is_plugin_active('woocommerce/woocommerce.php');

        $event_types = self::eventTypeLabels();
        ?>

        <ul id="wpae-crsch-exports-list">
            <?php foreach ($exports as $key => $export): ?>
                <li class="wpae-crsch-export-item">
                    <table class="form-table">
                        <tbody>
                            <tr class="wpae-crsch-bdb">
                                <th>
                                    <label for="wpae-crsch-<?php echo $key ?>-export">
                                        <?php _e('Export', WPAE_CRSCH_TD) ?>
                                    </label>
                                </th>

                                <td>
                                    <select class="wpae-crsch-input" id="wpae-crsch-<?php echo $key ?>-export" name="wpae_cron_scheduler_exports[<?php echo $key ?>][id]" required>
                                        <option value="">-- <?php _e('Select an export from the list', WPAE_CRSCH_TD) ?> --</option>

                                        <?php foreach ($wpae_exports as $wpae_export): ?>
                                            <option value="<?php echo esc_attr($wpae_export->id) ?>" <?php echo !empty($export['id']) && $wpae_export->id == $export['id'] ? 'selected' : '' ?>>
                                                <?php echo esc_html("#ID:$wpae_export->id - $wpae_export->friendly_name") ?>
                                            </option>
                                        <?php endforeach ?>
                                    </select>
                                </td>
                            </tr>

                            <?php foreach ($event_types as $type_key => $type_labels): ?>
                                <tr>
                                    <th><?php echo esc_html($type_labels['next_run']) ?></th>

                                    <td>
                                        <label>
                                            <input type="text" class="wpae-crsch-input regular-text js-wpae-crsch-uncheck" name="wpae_cron_scheduler_exports[<?php echo $key ?>][<?php echo $type_key ?>][next_run]" value="<?php echo esc_attr(!empty($export[$type_key]['next_run']) ? $export[$type_key]['next_run'] : '') ?>" required>
                                        </label>

                                        <p class="description">
                                            <?php printf(
                                                /* translators: 1: date format, 2: link to the strtotime() documentation */
                                                __('Format: %1$s or anything accepted by %2$s', WPAE_CRSCH_TD),
                                                '<code>YYYY-MM-DD HH:MM:SS</code>',
                                                '<a href="https://www.php.net/manual/function.strtotime.php" target="_blank"><code>strtotime()</code></a>'
                                            ) ?>
                                        </p>
                                    </td>
                                </tr>

                                <tr class="wpae-crsch-bdb">
                                    <th>
                                        <label for="wpae-crsch-<?php echo $key ?>-<?php echo $type_key ?>-recurrence">
                                            <?php echo esc_html($type_labels['recurrence']) ?>
                                        </label>
                                    </th>

                                    <td>
                                        <select class="wpae-crsch-input" id="wpae-crsch-<?php echo $key ?>-<?php echo $type_key ?>-recurrence" name="wpae_cron_scheduler_exports[<?php echo $key ?>][<?php echo $type_key ?>][recurrence]">
                                            <?php foreach (wp_get_schedules() as $schedule_key => $schedule): ?>
                                                <option value="<?php echo esc_attr($schedule_key) ?>" <?php echo !empty($export[$type_key]['recurrence']) && $schedule_key == $export[$type_key]['recurrence'] ? 'selected' : '' ?>>
                                                    <?php echo esc_html($schedule['display']) ?>
                                                </option>
                                            <?php endforeach ?>
                                        </select>
                                    </td>
                                </tr>
                            <?php endforeach ?>

                            <tr class="wpae-crsch-bdb">
                                <th>
                                    <label for="wpae-crsch-<?php echo $key ?>-trigger-times">
                                        <?php _e('Trigger at times of day', WPAE_CRSCH_TD) ?>
                                    </label>
                                </th>

                                <td>
                                    <input type="text" class="wpae-crsch-input regular-text" id="wpae-crsch-<?php echo $key ?>-trigger-times" name="wpae_cron_scheduler_exports[<?php echo $key ?>][trigger_times]" value="<?php echo esc_attr(!empty($export['trigger_times']) ? $export['trigger_times'] : '') ?>" placeholder="07:30, 11:30, 15:30, 19:30">

                                    <p class="description">
                                        <?php printf(
                                            /* translators: 1: time format, 2: site timezone */
                                            __('Optional. Comma separated times as %1$s in the site timezone (%2$s), also after daylight saving time changes. Runs in addition to the trigger above.', WPAE_CRSCH_TD),
                                            '<code>HH:MM</code>',
                                            esc_html(wp_timezone_string())
                                        ) ?>
                                    </p>
                                </td>
                            </tr>

                            <?php if ($is_woocommerce_active): ?>
                                <tr>
                                    <th>WooCommerce</th>

                                    <td>
                                        <label>
                                            <input class="wpae-crsch-input" type="checkbox" name="wpae_cron_scheduler_exports[<?php echo $key ?>][is_wc_products]" value="1" <?php echo !empty($export['is_wc_products']) ? 'checked="checked"' : '' ?>> <?php _e('Check if this is WooCommerce products export', WPAE_CRSCH_TD) ?>
                                        </label>
                                    </td>
                                </tr>
                            <?php endif ?>

                        </tbody>
                    </table>

                    <span class="wpae-crsch-delete-link">
                        <a href="#" class="delete js-wpae-crsch-remove-item">
                            <?php _e('Remove', WPAE_CRSCH_TD) ?>
                        </a>
                    </span>
                </li>
            <?php endforeach ?>
        </ul>

        <div>
            <button class="button js-wpae-crsch-add-item" type="button">
                + <?php _e('Add export', WPAE_CRSCH_TD) ?>
            </button>
        </div>

        <?php
    }
}
new AdminSettings;