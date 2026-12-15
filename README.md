# wp-all-export-cron-scheduler
WordPress plugin for setting up and running recurring export cron jobs for WP All Export.

See https://www.wpallimport.com/documentation/recurring/cron/.

Asana brief: https://app.asana.com/0/341576714325118/1158502185544681

## Usage

1. Activate plugin.
1. Set-up your exports in Admin > Settings > WPAE Cron Scheduler.
1. Use function `wpae_crsch_get_exports_list` to retrieve a list of exports from another plugin or theme.

## Trigger at times of day

Besides the recurring trigger, each export can be triggered at fixed times of day, e.g. `07:30, 11:30, 15:30, 19:30`.
The times are in the site timezone (Settings > General) and stay the same after daylight saving time changes.
Each run schedules the next one as a single WP-Cron event (`<prefix><export_name>_trigger_times`); the hourly monitor reschedules it if it goes missing.
Processing of the triggered export is done by the export's processing event, as usual.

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

Any errors that occur during HTTP calls are logged using Wonolog library.