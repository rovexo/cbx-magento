<?php
namespace Rovexo\Cbx\Cron;

use Rovexo_Cbx_KenedoLoader as KenedoLoader;

/**
 * Magento's cron tick for ConfigBox's recurring jobs (chat analysis, vendor relay, materials sync,
 * webhook delivery, payment polling, licence check, reminders about recommendations): the counterpart of WordPress' WP-Cron tick.
 *
 * Runs with the trigger 'magento-cron', which ConfigboxScheduledJobsHelper counts as a SCHEDULED run,
 * so the admin's "this job never ran on a schedule" notices clear once Magento's cron is running.
 * A job that is not needed here (payment polling on Magento, where Magento owns payment) is skipped
 * by runDue() itself.
 *
 * Never throws: one failing job is logged by runDue(), and anything else is logged here, so a
 * ConfigBox problem never marks Magento's cron job as failed for the jobs that come after it.
 */
class RunDueJobs
{
    const TRIGGER = 'magento-cron';

    /**
     * @return void
     */
    public function execute()
    {
        try {
            (new KenedoLoader())->initKenedo();
            \Rovexo\Cbx\Observer\InitKenedo::registerComponentObservers();
            $ran = \ConfigboxScheduledJobsHelper::runDue(self::TRIGGER);
            if ($ran) {
                \KLog::log('Magento cron ran ConfigBox jobs: ' . implode(', ', $ran), 'debug');
            }
        } catch (\Throwable $e) {
            if (class_exists('KLog', false)) {
                \KLog::log('Magento cron could not run the ConfigBox jobs: ' . $e->getMessage(), 'error');
            }
        }
    }
}
