<?php

namespace Webikon\WpAllExport\Scheduler;

use Inpsyde\Wonolog\Channels;
use Monolog\Logger;
use PMXE_Plugin;

class CronJobs
{
    /**
     * @var array Local storage for list of events.
     */
    private static $events;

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

        $processing_hook = $event['name'] . '_processing';
        $trigger_hook = $event['name'] . '_trigger';

        // Check and schedule processing job
        if (!wp_next_scheduled($processing_hook)) {
            $processing_time = self::firstRunInFuture(
                strtotime($event['processing']['next_run']),
                $event['processing']['recurrence']
            );

            wp_schedule_event(
                $processing_time,
                $event['processing']['recurrence'],
                $processing_hook
            );
        }

        // Check and schedule trigger job
        if (!wp_next_scheduled($trigger_hook)) {
            $trigger_time = self::firstRunInFuture(
                strtotime($event['trigger']['next_run']),
                $event['trigger']['recurrence']
            );

            wp_schedule_event(
                $trigger_time,
                $event['trigger']['recurrence'],
                $trigger_hook
            );
        }

        // Check and schedule the next trigger at a fixed time of day
        self::scheduleTriggerTimes($event);
    }

    /**
     * Move a first run that lies in the past to its next occurrence in the future.
     *
     * Without this, an event whose time of day has already passed today would be scheduled in the past
     * and WP-Cron would run it immediately, e.g. every export at once right after saving the settings.
     *
     * @param int|false $timestamp
     * @param string $recurrence
     * @return int
     */
    private static function firstRunInFuture($timestamp, $recurrence)
    {
        $now = time();

        if ($timestamp === false) {
            return $now;
        }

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
        if (!self::validateWPAE() || !self::getEvents()) {
            return;
        }

        foreach (self::getEvents() as $id => $event) {
            self::ensureCronJobScheduled($event);
        }
    }

    /**
     * Remove cron jobs events.
     */
    public static function remove()
    {
        if (!self::getEvents()) {
            return;
        }

        foreach (self::getEvents() as $event) {
            if (wp_next_scheduled($event['name'] . '_processing')) {
                wp_clear_scheduled_hook($event['name'] . '_processing');
            }

            if (wp_next_scheduled($event['name'] . '_trigger')) {
                wp_clear_scheduled_hook($event['name'] . '_trigger');
            }

            if (wp_next_scheduled($event['name'] . '_trigger_times')) {
                wp_clear_scheduled_hook($event['name'] . '_trigger_times');
            }
        }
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
            wp_clear_scheduled_hook($event['name'] . '_trigger_times');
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

        $exports = get_option('wpae_cron_scheduler_exports');
        if (!$exports) {
            return [];
        }

        $events = [];
        foreach ($exports as $export) {
            $events[$export['id']] = [
                'name' => WPAE_CRSCH_PREFIX . WPAE::getExportNameByID($export['id']),
                'processing' => $export['processing'],
                'trigger' => $export['trigger'],
                'trigger_times' => self::parseTriggerTimes(isset($export['trigger_times']) ? $export['trigger_times'] : ''),
            ];
        }

        self::$events = $events;
        return $events;
    }
}
