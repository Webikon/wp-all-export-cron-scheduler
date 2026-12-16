# wp-all-export-cron-scheduler
WordPress plugin for setting up and running recurring export cron jobs for WP All Export.

See https://www.wpallimport.com/documentation/recurring/cron/.

Asana brief: https://app.asana.com/0/341576714325118/1158502185544681

## Usage

1. Activate plugin.
1. Set-up your exports in Admin > Settings > WPAE Cron Scheduler.
1. Use function `wpae_crsch_get_exports_list` to retrieve a list of exports from another plugin or theme.

A "Next run" that can't be read (by `strtotime()`) isn't scheduled, rather than running right away: saving the settings
shows a warning for it, and it is logged (see below) whenever the plugin would schedule it.

## Trigger at times of day

Besides the recurring trigger, each export can be triggered at fixed times of day, e.g. `07:30, 11:30, 15:30, 19:30`.
The times are in the site timezone (Settings > General) and stay the same after daylight saving time changes.
Each run schedules the next one as a single WP-Cron event (`wpaecrsch_export_<id>_trigger_times`); the hourly monitor reschedules it if it goes missing.
Processing of the triggered export is done by the export's processing event, as usual.

## Cron events

Each export has these WP-Cron events, named by the export ID:

- `wpaecrsch_export_<id>_processing`: lets WP All Export process the next batch, if the export has anything pending,
- `wpaecrsch_export_<id>_trigger`: starts the export at its recurrence,
- `wpaecrsch_export_<id>_trigger_times`: starts the export at the next of its fixed times of day, if set.

`wpaecrsch_monitor_cron_jobs` re-adds missing events every hour. Since version 1.2.0 it has the argument `2`, which
is written together with the moved events below and marks that the move was saved.

Their callbacks are registered on every request (`init`, priority 0), so they are there wherever WP-Cron runs:
`wp-cron.php`, `wp cron event run`, `ALTERNATE_WP_CRON` and "Run now" in WP Crontrol. This needs no database query.

Up to version 1.1.0 the events were named by the export name (`wpaecrsch_<export_name>_trigger`), so renaming an export
orphaned its events and exports with the same name shared them. Version 1.2.0 moves the events to the ID-based names
on the first request after the update, at the same times and recurrences, so no export runs earlier than planned. Events left
behind by earlier renames or removed exports are deleted. For one day afterwards, events that reappear under the old
names are moved again; a copy of the cron array from before the update, saved back by a cron run that started earlier,
is migrated again as a whole. Until the move has been saved, no export callbacks are registered.

## Data format

```
array(
    array(
        'id' => 56,
        'is_wc_products' = 1    //  1 or 0, optional
    ),
    array(
        'id' => 27,
    ),
)
```

## Logging

Failed calls of the WP All Export cron URLs are logged with the `wonolog.log` action (Wonolog library), level warning,
channel `HTTP`: connection errors, responses with a status other than 2xx, and requests WP All Export refuses or skips
(HTTP 200 with a JSON `status` other than 2xx, e.g. "Request skipped" while the previous run hasn't finished). The cron
key is not logged. Connection errors are logged with the cURL error number (e.g. 28, timed out), not with their text,
which could contain the URL.

A "Next run" that can't be read is logged with level warning, channel `DEBUG`.

Without Wonolog (nothing listens to the `wonolog.log` action), the same entries go to PHP's `error_log()`, one line
each, for example:

```
WPAE Cron Scheduler HTTP.WARNING: WP All Export trigger request of export #5 returned HTTP 500 Internal Server Error {"export_id":5,"action":"trigger","status":500}
```

Where they end up depends on PHP's `error_log` setting: `wp-content/debug.log` when `WP_DEBUG` and `WP_DEBUG_LOG` are
on, otherwise usually the PHP or web server error log of the hosting.