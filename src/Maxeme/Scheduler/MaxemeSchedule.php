<?php

declare(strict_types=1);

namespace App\Maxeme\Scheduler;

use App\Service\AppSettings;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * MA-012 "One Cron" (as in symfony-auth-boilerplate, ADR-152): the whole app has ONE OS cron line, the
 * Messenger worker
 *
 *   * * * * * cd APP && [ ! -f var/maintenance.json ] && flock -n var/cron.lock PHP bin/console messenger:consume async scheduler_default --time-limit=3550 --sleep=5 --memory-limit=128M --env=prod >> var/log/messenger.log 2>&1
 *
 * and everything that used to have a cron line of its own runs inside that worker from this schedule
 * (the `scheduler_default` transport). Each job is the console command it always was, run in the worker
 * through Console's RunCommandMessage, so it can still be run by hand. Times are shop time (the
 * Settings timezone). A job that fails is logged by the worker and runs again at its next time.
 */
#[AsSchedule]
final class MaxemeSchedule implements ScheduleProviderInterface
{
    /** @var array<string, string> command => cron expression (shop time) */
    public const JOBS = [
        // Queued product / legacy imports, as soon as they are queued.
        'import:process' => '* * * * *',
        // Stock buckets drift check, hourly.
        'app:inventory-recalc' => '15 * * * *',
        // Today's follow-up reminders, before the shop opens.
        'app:maxeme:generate-reminders' => '0 5 * * *',
        // The service reminders that are due.
        'app:maxeme:send-service-reminders' => '0 9 * * *',
    ];

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly AppSettings $appSettings,
    ) {
    }

    public function getSchedule(): Schedule
    {
        $schedule = (new Schedule())
            // The worker restarts about once an hour: keep the last tick across restarts, and after a
            // gap run each missed job once, not once per missed time.
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true);
        $timezone = $this->appSettings->timezone();
        foreach (self::JOBS as $command => $cron) {
            $schedule->add(RecurringMessage::cron($cron, new RunCommandMessage($command, throwOnFailure: false), $timezone));
        }

        return $schedule;
    }
}
