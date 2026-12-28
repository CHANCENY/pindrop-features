<?php

use Cron\CronExpression;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\CronManager;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\SchedulerManager;

function image_style_install($plugin_id, $plugin)
{

    // create the cron job, cron schedule

    /**
     * @var SchedulerManager
     */
    $schedulerManager = getAppContainer()->get('cron.scheduler');
    $id = $schedulerManager->create([
        'name' => 'Image Styles cron job',
        'category' => 'Custom',
        'description' => "Job for doing async/sync tasks of image styles",
        "definition" => "default|default",
        "environment" => "development",
        "timezone" => "UTC",
        "notify" => false
    ]);

    if (is_int($id)) {

        /**
         * @var CronManager
         */
        $cronManager = getAppContainer()->get('cron.manager');

        $job = $cronManager->getJob($id);

        $timezone = $job['timezone'] ?? "Africa/Blantyre";

        $next_run = new CronExpression("* * * * *")
            ->getNextRunDate(timeZone: $timezone)->
            format('Y-m-d H:i:s');

        $schedulerManager->addSchedule([
            'job_name' => "Image style job queue drain",
            'expression' => '* * * * *',
            'status' => 'running',
            'next_run' => $next_run,
            'subscriber' => 'signals_slots.queue.subscriber',
            'job' => $id
        ]);
    }

    // Connect the image_style.derive signal to the derivative slot in async
    // mode. Async keeps file uploads fast: cron drains the queue.
    try {
        $database = getAppContainer()->get('database');

        $existing = $database->table('signal_connections')
            ->where('signal_key', '=', 'image_style.derive')
            ->where('slot_id', '=', 'image_style.generate_derivatives')
            ->first();

        if (!$existing) {
            $database->table('signal_connections')->insert([
                'signal_key' => 'image_style.derive',
                'slot_id' => 'image_style.generate_derivatives',
                'mode' => 'async',
                'active' => 1,
            ]);
        }
    } catch (Throwable) {
    }
}

function image_style_uninstall($plugin_id, $plugin)
{
    /**
     * @var SchedulerManager
     */
    $schedulerManager = getAppContainer()->get('cron.scheduler');

    /**
     * @var CronManager
     */
    $cronManager = getAppContainer()->get('cron.manager');

    try {
        $schedule = $schedulerManager->getScheduleByName('Image style job queue drain');
        $cronManager->delete($schedule->job);
        $schedulerManager->getScheduleByName('Image style job queue drain')?->delete();
    } catch (Throwable) {
    }

    try {
        $database = getAppContainer()->get('database');
        $database->table('signal_connections')
            ->where('signal_key', '=', 'image_style.derive')
            ->delete();
    } catch (Throwable) {
    }
}
