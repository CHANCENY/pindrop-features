<?php

namespace Simp\Pindrop\Modules\sunnify_downloader\src\Plugin\Subscriber;

use Simp\Pindrop\Modules\cron\src\Plugin\Subscriber\ScheduleSubscriber;
use Simp\Pindrop\Modules\sunnify_downloader\src\services\SunnifyLinks;
use Simp\Pindrop\Modules\sunnify_downloader\src\services\SunnifyRunner;

/**
 * Processes ONE pending link per invocation (downloads are long; the
 * schedule cadence sets throughput). The work runs once however many due
 * schedules point here; its log is then replayed onto each schedule before
 * finished(). Only log types the cron Log table accepts are used:
 * start | debug | warn | error | ok | info.
 *
 * Outcomes:
 *  - complete: hand the staged folders to the destination, mark completed.
 *  - partial (some tracks failed, others fine): retry while attempts remain
 *    (Sunnify resumes, so only the failed tracks are re-attempted); on the
 *    last attempt deliver what exists and mark completed with the failures
 *    recorded in last_error.
 *  - failed: retry unless fatal/out of attempts; when finally failed,
 *    deliver any tracks already staged by earlier attempts, else discard.
 */
class SunnifyCronSubscriber extends ScheduleSubscriber
{
    public function name(): string
    {
        return 'Sunnify Downloader Cron Subscriber';
    }

    public function id(): string
    {
        return 'sunnify_downloader_cron_subscriber';
    }

    public function runSchedules(array $schedules): string
    {
        if (empty($schedules)) {
            return '';
        }

        /** @var SunnifyLinks $links */
        $links = \getAppContainer()->get('sunnify.links');
        /** @var SunnifyRunner $runner */
        $runner = \getAppContainer()->get('sunnify.runner');

        $entries = [['Sunnify downloader run started', 'start']];
        $log = function (string $message, string $type) use (&$entries): void {
            $entries[] = [$message, $type];
        };

        $summary = $this->process($links, $runner, $log);

        foreach ($schedules as $schedule) {
            foreach ($entries as [$message, $type]) {
                $schedule->addLog($message, $type);
            }
            $schedule->finished();
        }

        return $summary;
    }

    private function process(SunnifyLinks $links, SunnifyRunner $runner, callable $log): string
    {
        $recovered = $links->recoverStale();
        if ($recovered > 0) {
            $log("Recovered {$recovered} interrupted download(s).", 'warn');
        }

        $pending = $links->nextPending(1);
        if (empty($pending)) {
            $log('No pending links to process.', 'info');
            return 'No pending links.';
        }

        $id = (int) $pending[0]['id'];
        if (!$links->claim($id)) {
            $log("Link #{$id} was claimed by another run — skipping.", 'info');
            return "Link #{$id} already claimed.";
        }

        $link = $links->find($id) ?? $pending[0];
        $log("Processing link #{$id} ({$link['name']}): {$link['link']}", 'info');

        $result = $runner->download($link, $log);
        $final = $links->attemptsExhausted($id);

        if ($result['outcome'] === 'complete') {
            $delivered = $runner->handoff($link, $log);
            $links->markCompleted($id, $delivered);
            $log("Link #{$id} completed — {$delivered} file(s) delivered.", 'ok');
            return "Link #{$id} completed ({$delivered} files).";
        }

        if ($result['outcome'] === 'partial') {
            $note = 'Partial: ' . $result['error'];
            if ($final) {
                $delivered = $runner->handoff($link, $log);
                $links->markCompleted($id, $delivered, $note);
                $log("Link #{$id} completed with failures — {$delivered} file(s) delivered. {$note}", 'warn');
                return "Link #{$id} completed with failures ({$delivered} files).";
            }
            $links->markAttemptFailed($id, $note . ' (will retry)');
            $log("{$note} — will retry; Sunnify skips tracks it already has.", 'warn');
            return "Link #{$id} partial, will retry.";
        }

        // failed
        $status = $links->markAttemptFailed($id, (string) $result['error'], (bool) $result['fatal']);
        $log("Link #{$id} failed: {$result['error']}", 'error');

        if ($status === 'failed') {
            $log('Out of attempts — marked failed.', 'warn');
            if ($runner->stagedAudioCount($link) > 0) {
                $delivered = $runner->handoff($link, $log);
                $log("Delivered {$delivered} track(s) downloaded by earlier attempts.", 'warn');
            } else {
                $runner->discardStaging($link);
            }
        } else {
            $log('Will retry on a later run.', 'warn');
        }

        return "Link #{$id} failed ({$status}).";
    }
}
