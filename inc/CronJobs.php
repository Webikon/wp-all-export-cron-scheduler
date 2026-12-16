<?php

namespace Webikon\WpAllExport\Scheduler;

use PMXE_Plugin;

class CronJobs
{
    /**
     * Hourly event that re-adds missing export events.
     */
    const MONITOR_HOOK = 'wpaecrsch_monitor_cron_jobs';

    /**
     * Arguments of the monitor event since version 2 of the hook names. The migration saves it in the same write
     * as the moved events, so the cron array itself shows whether that write happened. The callback ignores them.
     */
    const MONITOR_ARGS = [2];

    /**
     * Suffixes of the WP-Cron hooks of one export.
     */
    const HOOK_SUFFIXES = ['_processing', '_trigger', '_trigger_times'];

    /**
     * Option holding the version of the hook names and, for a while after the migration, the old hook names.
     */
    const STATE_OPTION = 'wpaecrsch_hooks';

    /**
     * Version 2: hook names are derived from the export ID instead of its name.
     */
    const HOOKS_VERSION = 2;

    /**
     * How long after the migration events found under the old hook names are still moved to the new ones.
     * They can reappear when a cron run that started before the update saves its stale copy of the cron array.
     */
    const LEGACY_WINDOW = 86400;

    /**
     * @var array Local storage for list of events.
     */
    private static $events;

    /**
     * @var bool Whether the events are under the ID-based hook names in this request, see upgrade().
     */
    private static $hooksMigrated = false;

    /**
     * Add cron jobs events.
     */
    public static function add()
    {
        if (!self::validateWPAE() || !self::getEvents()) {
            return;
        }

        foreach (self::getEvents() as $id => $event) {
            self::ensureCronJobScheduled($event);
        }
    }

    /**
     * Ensures that cron jobs are properly scheduled and reschedules them if missing
     * 
     * @param array $event The event configuration
     */
    private static function ensureCronJobScheduled($event)
    {
        // Validate if PMXE classes exist
        if (!class_exists('PMXE_Plugin') || !class_exists('PMXE_Export_Record')) {
            return;
        }

        // Check and schedule the processing and the trigger job
        foreach (['processing', 'trigger'] as $type) {
            $hook = $event['name'] . '_' . $type;

            if (wp_next_scheduled($hook)) {
                continue;
            }

            $next_run = isset($event[$type]['next_run']) ? trim((string) $event[$type]['next_run']) : '';
            $recurrence = isset($event[$type]['recurrence']) ? (string) $event[$type]['recurrence'] : '';
            $timestamp = self::parseNextRun($next_run);

            // Not "now" instead: the export would run right away, on every settings save and every hour (monitor)
            if ($timestamp === false) {
                self::log(new \WP_Error(
                    'wpaecrsch_invalid_next_run',
                    sprintf('"Next run" of the %s of export #%d can\'t be read, so it isn\'t scheduled', $type, $event['id']),
                    [
                        'export_id' => (int) $event['id'],
                        'event' => $type,
                        'next_run' => $next_run,
                    ]
                ), 'DEBUG');

                continue;
            }

            wp_schedule_event(self::firstRunInFuture($timestamp, $recurrence), $recurrence, $hook);
        }

        // Check and schedule the next trigger at a fixed time of day
        self::scheduleTriggerTimes($event);
    }

    /**
     * The time of a "Next run" setting, as the scheduler reads it.
     *
     * @param string $next_run
     * @return int|false False if it can't be read.
     */
    public static function parseNextRun($next_run)
    {
        $next_run = trim((string) $next_run);

        return $next_run === '' ? false : strtotime($next_run);
    }

    /**
     * Move a first run that lies in the past to its next occurrence in the future.
     *
     * Without this, an event whose time of day has already passed today would be scheduled in the past
     * and WP-Cron would run it immediately, e.g. every export at once right after saving the settings.
     *
     * @param int $timestamp
     * @param string $recurrence
     * @return int
     */
    private static function firstRunInFuture($timestamp, $recurrence)
    {
        $now = time();

        if ($timestamp >= $now) {
            return $timestamp;
        }

        // Adjust to today while keeping the time
        $timestamp = strtotime(date('Y-m-d ', $now) . date('H:i:s', $timestamp));

        $schedules = wp_get_schedules();
        $interval = isset($schedules[$recurrence]['interval']) ? (int) $schedules[$recurrence]['interval'] : 0;

        if ($interval > 0 && $timestamp < $now) {
            $timestamp += (int) ceil(($now - $timestamp) / $interval) * $interval;
        }

        return $timestamp;
    }

    /**
     * Schedule the next trigger at one of the export's fixed times of day, unless one is already scheduled.
     *
     * Single events are used instead of a recurring one, because WP-Cron recurrences have a fixed interval
     * in UTC: a daily event would move by an hour on every daylight saving time change.
     *
     * @param array $event The event configuration
     */
    public static function scheduleTriggerTimes($event)
    {
        $hook = $event['name'] . '_trigger_times';

        if (empty($event['trigger_times']) || wp_next_scheduled($hook)) {
            return;
        }

        $next = self::nextTriggerTime($event['trigger_times']);

        if ($next) {
            wp_schedule_single_event($next, $hook);
        }
    }

    /**
     * Get the timestamp of the next of the given times of day in the site timezone.
     *
     * @param string[] $times Times as HH:MM, see parseTriggerTimes()
     * @param int|null $now Current timestamp, for testing
     * @return int|null
     */
    public static function nextTriggerTime(array $times, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone(wp_timezone());
        $next = null;

        foreach ([0, 1] as $days) {
            // Move from noon, so a DST change around midnight can't push the date by an extra day
            $day = $today->setTime(12, 0)->modify("+$days day");

            foreach ($times as $time) {
                list($hour, $minute) = explode(':', $time);
                // A time that doesn't exist on the day clocks spring forward (e.g. 02:30) runs an hour later,
                // like with system cron, rather than being skipped for that day
                $timestamp = $day->setTime((int) $hour, (int) $minute)->getTimestamp();

                if ($timestamp > $now && ($next === null || $timestamp < $next)) {
                    $next = $timestamp;
                }
            }
        }

        return $next;
    }

    /**
     * Parse a list of times of day like "07:30, 11:30" into sorted unique HH:MM values. Invalid values are skipped.
     *
     * @param mixed $value
     * @return string[]
     */
    public static function parseTriggerTimes($value)
    {
        if (!is_string($value)) {
            return [];
        }

        $times = [];

        foreach (preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $time) {
            if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $matches)) {
                $times[] = sprintf('%02d:%02d', $matches[1], $matches[2]);
            }
        }

        $times = array_values(array_unique($times));
        sort($times);

        return $times;
    }

    /**
     * Validate if WP All Export Pro plugin is properly loaded
     * 
     * @return bool
     */
    private static function validateWPAE()
    {
        if (!class_exists('PMXE_Plugin') || !class_exists('PMXE_Export_Record')) {
            return false;
        }
        return true;
    }

    /**
     * Monitor and fix missing cron jobs
     */
    public static function monitorCronJobs()
    {
        // Don't add events under the new names while the old ones may still be there
        if (!self::$hooksMigrated || !self::validateWPAE() || !self::getEvents()) {
            return;
        }

        foreach (self::getEvents() as $id => $event) {
            self::ensureCronJobScheduled($event);
        }
    }

    /**
     * Remove cron jobs events.
     *
     * @param array|null $events Events as returned by buildEvents(), defaults to the current settings
     */
    public static function remove($events = null)
    {
        if ($events === null) {
            $events = self::getEvents();
        }

        foreach ($events as $event) {
            foreach (self::HOOK_SUFFIXES as $suffix) {
                // All instances, also with arguments (the migration keeps them as they were)
                wp_unschedule_hook($event['name'] . $suffix);
            }
        }
    }

    /**
     * Remove every export event of this plugin, whether or not its export is still in the settings.
     *
     * Used on deactivation, where the settings or WP All Export may no longer be available.
     */
    public static function removeAll()
    {
        $crons = _get_cron_array();

        if (!is_array($crons)) {
            return;
        }

        $updated = self::withoutExportHooks($crons, []);

        if ($updated !== $crons) {
            _set_cron_array($updated);
        }
    }

    /**
     * Remove all export events of this plugin from a cron array, except those of the given hooks.
     *
     * Recognizes the hooks by their name (prefix and suffix), so it also finds events whose export was renamed
     * under the old name-based hooks, or removed from the settings.
     *
     * @param array $crons As returned by _get_cron_array()
     * @param array $keep Hook names as keys
     * @return array
     */
    private static function withoutExportHooks(array $crons, array $keep)
    {
        $pattern = self::exportHookPattern();

        foreach ($crons as $timestamp => $hooks) {
            if (!is_array($hooks)) {
                continue;
            }

            foreach (array_keys($hooks) as $hook) {
                if (is_string($hook) && !isset($keep[$hook]) && preg_match($pattern, $hook)) {
                    unset($crons[$timestamp][$hook]);
                }
            }

            if (!$crons[$timestamp]) {
                unset($crons[$timestamp]);
            }
        }

        return $crons;
    }

    /**
     * Regular expression matching the export hooks of this plugin, old and new names.
     *
     * @return string
     */
    private static function exportHookPattern()
    {
        return '/^' . preg_quote(WPAE_CRSCH_PREFIX, '/') . '.+(?:_processing|_trigger|_trigger_times)$/';
    }

    /**
     * Get the hook name prefix of an export, e.g. "wpaecrsch_export_12" for "wpaecrsch_export_12_trigger".
     *
     * Based on the ID, so renaming an export keeps its events and two exports never share them.
     *
     * @param int $id Export ID
     * @return string
     */
    public static function hookName($id)
    {
        return WPAE_CRSCH_PREFIX . 'export_' . (int) $id;
    }

    /**
     * Get the hooks that the current settings use, as keys.
     *
     * @return array
     */
    private static function currentHooks()
    {
        $hooks = [];

        foreach (self::getEvents() as $event) {
            $hooks[$event['name'] . '_processing'] = true;
            $hooks[$event['name'] . '_trigger'] = true;

            if (!empty($event['trigger_times'])) {
                $hooks[$event['name'] . '_trigger_times'] = true;
            }
        }

        return $hooks;
    }

    /**
     * Move the events from the old name-based hooks to the ID-based ones, once, and afterwards for LEGACY_WINDOW
     * whenever they turn up again. Runs on every request, so it must stay cheap once done.
     *
     * @return bool Whether the events are under the ID-based names: only then may their callbacks be registered,
     *              else a callback could run an old event of another export (old name "Export 5", new #5)
     */
    public static function upgrade()
    {
        self::$hooksMigrated = false;

        // The old hook names need the export records of WP All Export: wait until it's loaded
        if (!self::validateWPAE()) {
            return false;
        }

        $state = get_option(self::STATE_OPTION);

        if (!self::isMigrated($state)) {
            self::$hooksMigrated = self::migrateHookNames();
            return self::$hooksMigrated;
        }

        self::$hooksMigrated = true;

        if (empty($state['legacy_until'])) {
            return true;
        }

        if (time() > (int) $state['legacy_until']) {
            unset($state['legacy'], $state['legacy_until']);
            update_option(self::STATE_OPTION, $state, true);
            return true;
        }

        $crons = _get_cron_array();

        if (!is_array($crons)) {
            return true;
        }

        $current = self::currentHooks();

        if (self::isCopyFromBefore($crons)) {
            // A cron run that started before the migration saved its copy of the cron array: all its events are
            // under the old names, also those whose old name is a current one (an export named "Export 5" while
            // export #5 exists). Migrate it as a whole again, as the first time, with the names of that time.
            $updated = self::migratedCrons($crons, isset($state['legacy']) ? $state['legacy'] : [], $current);
        } else {
            // Old events added since the migration, e.g. by a request that loaded the previous version. Skip old
            // names that are current ones: an event already scheduled under the new name is newer, keep it. Events
            // of earlier renamed or removed exports, rescheduled by such a request, are deleted as in the migration.
            $legacy = isset($state['legacy']) ? array_diff_key($state['legacy'], $current) : [];
            $updated = self::moveEvents($crons, $legacy, false);
            $updated = self::withMonitorMarker(self::withoutExportHooks($updated, $current));
        }

        // Not saved: old events are still there, so no callbacks and no monitor in this request, as above
        if ($updated !== $crons && !_set_cron_array($updated)) {
            self::$hooksMigrated = false;
            return false;
        }

        return true;
    }

    /**
     * Whether a value of the STATE_OPTION option says the hook names are migrated.
     *
     * @param mixed $state
     * @return bool
     */
    private static function isMigrated($state)
    {
        return is_array($state) && isset($state['version']) && (int) $state['version'] >= self::HOOKS_VERSION
            && empty($state['pending']);
    }

    /**
     * Mark the migration as done: the cron array was saved.
     *
     * @param array $state
     */
    private static function confirmMigration(array $state)
    {
        unset($state['pending']);
        update_option(self::STATE_OPTION, $state, true);
    }

    /**
     * Give the monitor event of a cron array the MONITOR_ARGS arguments, keeping its next time.
     *
     * @param array $crons As returned by _get_cron_array()
     * @return array
     */
    private static function withMonitorMarker(array $crons)
    {
        $marker = md5(serialize(self::MONITOR_ARGS));
        $instances = 0;
        $marked = false;

        foreach ($crons as $hooks) {
            if (is_array($hooks) && isset($hooks[self::MONITOR_HOOK])) {
                $instances += count($hooks[self::MONITOR_HOOK]);
                $marked = $marked || isset($hooks[self::MONITOR_HOOK][$marker]);
            }
        }

        // Already the one marked monitor event: unchanged, so nothing is written
        if ($instances === 1 && $marked) {
            return $crons;
        }

        $next = null;

        foreach ($crons as $timestamp => $hooks) {
            if (!is_array($hooks) || !isset($hooks[self::MONITOR_HOOK])) {
                continue;
            }

            if ($next === null) {
                $next = $timestamp;
            }

            unset($crons[$timestamp][self::MONITOR_HOOK]);

            if (!$crons[$timestamp]) {
                unset($crons[$timestamp]);
            }
        }

        // Without a monitor event, run it right away, as registerHooks() would
        $next = $next === null ? time() : $next;

        $crons[$next][self::MONITOR_HOOK][$marker] = [
            'schedule' => 'hourly',
            'args' => self::MONITOR_ARGS,
            'interval' => HOUR_IN_SECONDS,
        ];

        uksort($crons, 'strnatcasecmp');

        return $crons;
    }

    /**
     * Old hook names of the exports in the current settings, with the new names they move to.
     *
     * Needs the export records of WP All Export: one query per export.
     *
     * @return array<string, string[]>
     */
    private static function oldNameMoves()
    {
        $moves = [];

        foreach (self::getEvents() as $id => $event) {
            $old_name = WPAE_CRSCH_PREFIX . WPAE::getExportNameByID($id);

            foreach (self::HOOK_SUFFIXES as $suffix) {
                // Exports with the same name shared their hooks: each of them gets the shared event. The old name
                // may also be the new name of this export (no name) or of another one (named e.g. "Export 5").
                $moves[$old_name . $suffix][] = $event['name'] . $suffix;
            }
        }

        return $moves;
    }

    /**
     * The cron array of version 1 with its events under the new names.
     *
     * @param array $crons
     * @param array<string, string[]> $moves From oldNameMoves().
     * @param array<string, true> $current From currentHooks().
     * @return array
     */
    private static function migratedCrons(array $crons, array $moves, array $current)
    {
        // The old events replace whatever is scheduled under the new names: before this version, that can only
        // be an event left behind by an export renamed from e.g. "Export 5"
        $updated = self::moveEvents($crons, $moves, true);

        // Events left behind by exports renamed or removed earlier, which nothing runs anymore
        $updated = self::withoutExportHooks($updated, $current);

        return self::withMonitorMarker($updated);
    }

    /**
     * Whether the cron array is a copy from before the migration, saved back by a cron run that started earlier.
     *
     * Version 1 scheduled the monitor event without arguments on every request; the migration replaces it by the
     * marked one in the same write. A monitor event deleted by hand or lost otherwise leaves neither of them.
     *
     * @param array $crons
     * @return bool
     */
    private static function isCopyFromBefore(array $crons)
    {
        if (self::hasMonitorMarker($crons)) {
            return false;
        }

        foreach ($crons as $hooks) {
            if (is_array($hooks) && !empty($hooks[self::MONITOR_HOOK])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the cron array has the monitor event with MONITOR_ARGS, which only a migrated cron array has.
     *
     * @param array $crons
     * @return bool
     */
    private static function hasMonitorMarker(array $crons)
    {
        $marker = md5(serialize(self::MONITOR_ARGS));

        foreach ($crons as $hooks) {
            if (is_array($hooks) && isset($hooks[self::MONITOR_HOOK][$marker])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Move the events of the name-based hooks (version 1) to the ID-based ones at the same times.
     *
     * @return bool Whether the events are under the ID-based names now
     */
    private static function migrateHookNames()
    {
        // Read the latest state: another request may have migrated since this one started
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete(self::STATE_OPTION, 'options');

        $state = get_option(self::STATE_OPTION);

        if (self::isMigrated($state)) {
            return true;
        }

        $current = self::currentHooks();
        $pending = is_array($state) && !empty($state['pending']);

        if ($pending && isset($state['legacy'])) {
            // The names of the first attempt: the old events still have them, also if an export was renamed since
            $moves = $state['legacy'];
        } else {
            $moves = self::oldNameMoves();

            // Saved before the cron array, as pending: if the cron array isn't saved below, the next request checks
            // whether it still has to migrate it, and never migrates a migrated array. For a day, upgrade() checks
            // for old events again, with these names (an export may be renamed meanwhile).
            $state = [
                'version' => self::HOOKS_VERSION,
                'pending' => true,
                'legacy' => $moves,
                'legacy_until' => time() + self::LEGACY_WINDOW,
            ];

            if (!update_option(self::STATE_OPTION, $state, true)) {
                return false;
            }
        }

        // Read the latest cron array only now, right before the one write below: what other requests schedule while
        // the export names are looked up and the state is saved would be overwritten
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('cron', 'options');

        $crons = _get_cron_array();

        if (!is_array($crons)) {
            $crons = [];
        }

        // The monitor event with the new arguments is saved only with a migrated array: another request migrated it
        // meanwhile, or an earlier one saved it but not the state. Migrating it again would drop its events (see
        // moveEvents()). Else migrate it (again), with the times the events have now.
        if (self::hasMonitorMarker($crons)) {
            self::confirmMigration($state);
            return true;
        }

        $updated = self::migratedCrons($crons, $moves, $current);

        // One write: the old events are never removed without their replacements
        if ($updated !== $crons && !_set_cron_array($updated)) {
            return false;
        }

        self::confirmMigration($state);
        return true;
    }

    /**
     * Move scheduled events from old hooks to new ones in a cron array, keeping their times and recurrences.
     *
     * Every stored instance is copied as it is (timestamp, arguments, recurrence and its interval), not recalculated
     * from the settings: the exports keep running exactly when they would have, nothing is moved earlier or into
     * the past, and a recurrence that is no longer registered still works, as WP-Cron keeps the interval.
     *
     * @param array $crons As returned by _get_cron_array()
     * @param array $moves Old hook => list of new hooks; a new hook gets the events of one old hook at most
     * @param bool $replace Whether to replace all events of the current exports' hooks with the old events,
     *                      none for a hook without old events; otherwise events already scheduled under a new
     *                      hook are kept and its old events only removed
     * @return array
     */
    private static function moveEvents(array $crons, array $moves, $replace)
    {
        $current = self::currentHooks();
        $found = [];

        // Read all old events first: an old hook can also be a new one
        foreach ($crons as $timestamp => $hooks) {
            if (!is_array($hooks)) {
                continue;
            }

            foreach ($hooks as $hook => $instances) {
                if (isset($moves[$hook]) && is_array($instances) && $instances) {
                    $found[$hook][$timestamp] = $instances;
                }
            }
        }

        if (!$found && !$replace) {
            return $crons;
        }

        $targets = [];

        foreach ($found as $old_hook => $instances) {
            foreach ((array) $moves[$old_hook] as $new_hook) {
                // Only hooks that something will run
                if (isset($current[$new_hook])) {
                    $targets[$new_hook] = $instances;
                }
            }
        }

        $remove = $found;

        if ($replace) {
            $remove += $current;
        }

        foreach ($crons as $timestamp => $hooks) {
            if (!is_array($hooks)) {
                continue;
            }

            $crons[$timestamp] = array_diff_key($hooks, $remove);

            if (!$crons[$timestamp]) {
                unset($crons[$timestamp]);
            }
        }

        $scheduled = [];

        foreach ($crons as $hooks) {
            if (is_array($hooks)) {
                $scheduled += $hooks;
            }
        }

        foreach ($targets as $new_hook => $instances) {
            if (isset($scheduled[$new_hook])) {
                continue;
            }

            foreach ($instances as $timestamp => $events) {
                $crons[$timestamp][$new_hook] = $events;
            }
        }

        // WP-Cron expects the timestamps in order
        uksort($crons, 'strnatcasecmp');

        return $crons;
    }

    /**
     * Register the callbacks of the export events.
     *
     * Needs no database query: the hook names come from the export IDs in the autoloaded settings.
     */
    public static function registerHooks()
    {
        $events = self::getEvents();

        if (!$events) {
            return;
        }

        // Add monitoring cron job
        if (!wp_next_scheduled(self::MONITOR_HOOK, self::MONITOR_ARGS)) {
            wp_schedule_event(time(), 'hourly', self::MONITOR_HOOK, self::MONITOR_ARGS);
        }

        foreach ($events as $id => $event) {
            add_action($event['name'] . '_processing', function () use ($id) {
                self::process($id);
            });

            add_action($event['name'] . '_trigger', function () use ($id) {
                self::trigger($id);
            });

            // Trigger at fixed times of day in the site timezone, in addition to the recurring trigger above
            if (!empty($event['trigger_times'])) {
                add_action($event['name'] . '_trigger_times', function () use ($id, $event) {
                    // Schedule the next run first, so a slow or failing export can't break the chain
                    self::scheduleTriggerTimes($event);

                    self::trigger($id);
                });
            }
        }
    }

    /**
     * Let WP All Export process the next batch of an export, if it has anything to do.
     *
     * @param int $id Export ID
     */
    public static function process($id)
    {
        global $wpdb;

        // If there's nothing waiting to be processed, there's no point in bootstrapping the entire WordPress environment via wp-load.php.
        $state = $wpdb->get_row($wpdb->prepare(
            "SELECT triggered, processing, executing FROM {$wpdb->prefix}pmxe_exports WHERE id = %d",
            $id
        ));

        if (!$state || (!$state->triggered && !$state->processing && !$state->executing)) {
            return;
        }

        self::requestWPAE($id, 'processing');
    }

    /**
     * Let WP All Export start an export.
     *
     * @param int $id Export ID
     */
    public static function trigger($id)
    {
        self::requestWPAE($id, 'trigger');
    }

    /**
     * Call the cron URL of WP All Export and log failures.
     *
     * @param int $id Export ID
     * @param string $action "trigger" or "processing"
     */
    private static function requestWPAE($id, $action)
    {
        if (!self::validateWPAE()) {
            return;
        }

        // Cron jobs key from WP All Export
        $cron_job_key = PMXE_Plugin::getInstance()->getOption('cron_job_key');

        $response = wp_remote_get(home_url("/wp-load.php?export_key=$cron_job_key&export_id=$id&action=$action"), array('timeout' => 600));

        if (is_wp_error($response)) {
            // The error of the HTTP API names neither the export nor the action, so it's logged as part of ours
            list($description, $details) = self::describeTransportError($response);

            self::log(new \WP_Error(
                'wpaecrsch_http_error',
                rtrim(sprintf('WP All Export %s request of export #%d failed: %s', $action, $id, $description), ': '),
                array_merge(['export_id' => (int) $id, 'action' => $action], $details)
            ), 'HTTP');
            return;
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code >= 200 && $code < 300) {
            self::logRefusal($id, $action, wp_remote_retrieve_body($response), (string) $cron_job_key);
            return;
        }

        // Neither the URL nor the response is logged: they contain or may repeat the cron key, in any encoding
        self::log(new \WP_Error(
            'wpaecrsch_http_status',
            sprintf(
                'WP All Export %s request of export #%d returned HTTP %d %s',
                $action,
                $id,
                $code,
                // Not the reason phrase of the response, which a proxy could fill with the URL and the key
                get_status_header_desc($code)
            ),
            [
                'export_id' => (int) $id,
                'action' => $action,
                'status' => $code,
            ]
        ), 'HTTP');
    }

    /**
     * Log a cron request that WP All Export refused or skipped.
     *
     * It answers those with HTTP 200 and a JSON status of its own, e.g. 403 and "Export #5 already triggered.
     * Request skipped." when the previous run hasn't finished. Other answers (no JSON, a 2xx status) aren't logged.
     *
     * @param int $id Export ID
     * @param string $action "trigger" or "processing"
     * @param string $body Response body
     * @param string $cron_job_key
     */
    private static function logRefusal($id, $action, $body, $cron_job_key)
    {
        $data = json_decode((string) $body, true);

        if (!is_array($data) || !isset($data['status']) || !is_numeric($data['status'])) {
            return;
        }

        $status = (int) $data['status'];

        if ($status >= 200 && $status < 300) {
            return;
        }

        // WP All Export's own text, which names only the export. Left out if it contains the cron key anyway.
        $message = isset($data['message']) && is_string($data['message'])
            ? trim(wp_strip_all_tags(html_entity_decode($data['message'], ENT_QUOTES, 'UTF-8')))
            : '';

        if ($cron_job_key !== '' && strpos($message, $cron_job_key) !== false) {
            $message = '';
        }

        self::log(new \WP_Error(
            'wpaecrsch_request_refused',
            rtrim(sprintf(
                'WP All Export refused the %s request of export #%d with status %d: %s',
                $action,
                $id,
                $status,
                mb_substr($message, 0, 200)
            ), ': '),
            [
                'export_id' => (int) $id,
                'action' => $action,
                'status' => $status,
            ]
        ), 'HTTP');
    }

    /**
     * Log a warning with Wonolog, or with error_log() when nothing listens to the wonolog.log action (Wonolog
     * isn't installed, isn't set up or is disabled).
     *
     * @param \WP_Error $error Message, with the context as error data
     * @param string $channel Wonolog channel, e.g. "HTTP"
     */
    private static function log(\WP_Error $error, $channel)
    {
        if (has_action('wonolog.log')) {
            do_action('wonolog.log', $error, 300, $channel);
            return;
        }

        $context = $error->get_error_data();
        $context = is_array($context) && $context ? wp_json_encode($context, JSON_UNESCAPED_SLASHES) : '';

        error_log(rtrim(sprintf(
            'WPAE Cron Scheduler %s.WARNING: %s %s',
            $channel,
            self::oneLine($error->get_error_message()),
            is_string($context) ? $context : ''
        )));
    }

    /**
     * Replace line breaks and other control characters with spaces, so a log entry can't span lines that look
     * like entries of their own.
     *
     * @param string $text
     * @return string
     */
    private static function oneLine($text)
    {
        // Byte by byte, so it also works for text that isn't valid UTF-8: C0 controls and DEL, and the UTF-8
        // sequences of the C1 controls (with NEL) and of the line and paragraph separators U+2028 and U+2029
        return preg_replace('/(?:[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9])+/', ' ', (string) $text);
    }

    /**
     * Describe an error of the HTTP API with known values only, e.g. "cURL error 28 (timed out)".
     *
     * Neither its text nor an unknown code is logged: a transport or a pre_http_request filter could put anything
     * into them, the cron URL and key included, in any encoding.
     *
     * @param \WP_Error $error
     * @return array Description, and details for the log context
     */
    private static function describeTransportError(\WP_Error $error)
    {
        $code = $error->get_error_code();
        $details = ['error' => in_array($code, ['http_request_failed', 'http_request_not_executed'], true) ? $code : 'other'];

        // WP_HTTP_BLOCK_EXTERNAL or a filter
        if ($code === 'http_request_not_executed') {
            return ['blocked by WordPress', $details];
        }

        // "cURL error 28: Operation timed out after …" from the cURL transport of WordPress
        if ($code !== 'http_request_failed' || !preg_match('/^cURL error (\d{1,3}):/', (string) $error->get_error_message(), $matches)) {
            return ['', $details];
        }

        $curl_error = (int) $matches[1];
        $details['curl_error'] = $curl_error;

        $names = [
            6 => 'could not resolve host',
            7 => 'could not connect',
            28 => 'timed out',
            35 => 'TLS handshake failed',
            47 => 'too many redirects',
            52 => 'empty reply',
            56 => 'connection broken while receiving',
            60 => 'TLS certificate not trusted',
        ];

        return [
            isset($names[$curl_error]) ? sprintf('cURL error %d (%s)', $curl_error, $names[$curl_error]) : sprintf('cURL error %d', $curl_error),
            $details,
        ];
    }

    /**
     * Reschedule the pending fixed-time triggers, e.g. after the site timezone changed.
     */
    public static function rescheduleTriggerTimes()
    {
        if (!self::validateWPAE() || !self::getEvents()) {
            return;
        }

        foreach (self::getEvents() as $event) {
            wp_unschedule_hook($event['name'] . '_trigger_times');
            self::scheduleTriggerTimes($event);
        }
    }

    /**
     * Forget the cached events, so the next getEvents() call reads the settings again.
     */
    public static function resetEvents()
    {
        self::$events = null;
    }

    /**
     * Get cron jobs events.
     *
     * @return array
     */
    public static function getEvents()
    {
        if (is_array(self::$events)) {
            //  event already loaded
            return self::$events;
        }

        // Validate PMXE classes before proceeding
        if (!self::validateWPAE()) {
            return [];
        }

        self::$events = self::buildEvents(get_option('wpae_cron_scheduler_exports'));
        return self::$events;
    }

    /**
     * Build the cron jobs events from a value of the "wpae_cron_scheduler_exports" option.
     *
     * @param mixed $exports
     * @return array Events by export ID
     */
    public static function buildEvents($exports)
    {
        if (!is_array($exports)) {
            return [];
        }

        $events = [];
        foreach ($exports as $export) {
            if (!is_array($export) || empty($export['id'])) {
                continue;
            }

            $id = (int) $export['id'];

            $events[$id] = [
                'id' => $id,
                'name' => self::hookName($id),
                'processing' => isset($export['processing']) ? $export['processing'] : [],
                'trigger' => isset($export['trigger']) ? $export['trigger'] : [],
                'trigger_times' => self::parseTriggerTimes(isset($export['trigger_times']) ? $export['trigger_times'] : ''),
            ];
        }

        return $events;
    }
}
