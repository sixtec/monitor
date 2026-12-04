<?php

namespace Sixtec\Monitor\Probes;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;
use Sixtec\Monitor\Contracts\Probe;
use Sixtec\Monitor\Monitor;
use Sixtec\Monitor\Result;
use Sixtec\Monitor\ScheduledTaskState;
use Sixtec\Monitor\Status;
use Throwable;

/**
 * Each task marked `->monitored()` as a component:
 *
 * - critical when its last due run (by its cron, minus a grace) did not
 *   start, or when the last run failed;
 * - ok when the last run succeeded or one is running now;
 * - unknown right after a deploy, until the first due run comes;
 * - nothing for a task that does not run in this environment.
 *
 * The Scheduler probe answers "is cron running at all?"; this one answers
 * "did the nightly billing run?".
 */
class ScheduledTasks implements Probe
{
    public function __construct(private Monitor $monitor) {}

    public function check(): iterable
    {
        if (! class_exists(Schedule::class) || ! class_exists(CronExpression::class)) {
            return;
        }

        // The app defines its schedule when Schedule is resolved; that is
        // when its `->monitored()` calls register the tasks.
        app(Schedule::class);

        foreach ($this->monitor->tasks() as $key => $task) {
            $result = $this->evaluate($key, $task['label'], $task['event'], $task['grace']);

            if ($result !== null) {
                yield $result;
            }
        }
    }

    private function evaluate(string $key, string $label, Event $event, ?int $grace): ?Result
    {
        if (! $event->runsInEnvironment(app()->environment())) {
            return null;
        }

        $component = 'task_'.$key;

        if (app()->isDownForMaintenance() && ! $event->evenInMaintenanceMode) {
            return Result::unknown($component, $label, 'Paused: the app is in maintenance mode.');
        }

        $state = ScheduledTaskState::get($key);
        $due = $this->lastDueRun($event, $grace);
        $started = $state['started_at'] ?? null;

        if ($started === null || $started < $due) {
            return ScheduledTaskState::firstSeen($key) > $due
                ? Result::unknown($component, $label, 'No run recorded yet.')
                : Result::critical($component, $label, 'Did not run at '.$this->time($due).'.', null, ['due_at' => $due, 'last_started_at' => $started]);
        }

        $finished = $state['finished_at'] ?? null;

        if ($finished === null || $finished < $started) {
            return Result::ok($component, $label, 'Running since '.$this->time($started).'.', null, ['started_at' => $started]);
        }

        $metrics = ['last_run_at' => $started, 'duration_seconds' => $state['duration_seconds'] ?? null, 'exit_code' => $state['exit_code'] ?? null];

        if (($state['failed_at'] ?? 0) > ($state['succeeded_at'] ?? 0)) {
            return new Result($component, $label, Status::Critical, 'Failed at '.$this->time($finished).' (exit code '.($state['exit_code'] ?? '?').').', null, $metrics);
        }

        $duration = $state['duration_seconds'] ?? null;

        return Result::ok($component, $label, 'Last run at '.$this->time($started).($duration !== null ? " · {$duration}s" : '').'.', null, $metrics);
    }

    /**
     * When the task should last have started, leaving it `grace` minutes to
     * get going. Cron on shared hosting fires every 15 minutes, so the grace
     * is never shorter than the scheduler's own interval.
     */
    private function lastDueRun(Event $event, ?int $grace): int
    {
        $grace ??= max(
            (int) config('sixtec-monitor.tasks.grace_minutes', 5),
            (int) config('sixtec-monitor.scheduler.expected_minutes', 1) + 1,
        );

        try {
            return (new CronExpression($event->getExpression()))
                ->getPreviousRunDate(Date::now()->subMinutes($grace), 0, true, $event->timezone)
                ->getTimestamp();
        } catch (Throwable) {
            return Date::now()->subMinutes($grace)->getTimestamp();
        }
    }

    private function time(int $timestamp): string
    {
        $time = Date::createFromTimestamp($timestamp, (string) config('app.timezone', 'UTC'));

        return $time->isSameDay(Date::now()->setTimezone($time->getTimezone())) ? $time->format('H:i') : $time->format('M j, H:i');
    }
}
