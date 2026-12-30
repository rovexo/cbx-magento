<?php

/**
 * configbox:webhooks:deliver — send the webhook deliveries that are due.
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The webhook delivery pass, for cron: queued deliveries and the failed ones whose retry is due.
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class WebhooksDeliverCommand extends AbstractConfigboxCommand
{

    protected function configure(): void
    {
        $this->setName('configbox:webhooks:deliver');
        $this->addOption(
            'now',
            null,
            InputOption::VALUE_NONE,
            'Every pending or failed delivery of an active webhook, due or not - not only the ones whose retry time has come.'
        );

        $this->addOption(
            'limit',
            null,
            InputOption::VALUE_REQUIRED,
            'At most this many attempts in one pass. Default: 200.'
        );

        $this->addOption(
            'test',
            null,
            InputOption::VALUE_REQUIRED,
            'Instead of the pass: send the test event to this webhook (by id) and report the answer.'
        );

        $this->setDescription('Send the webhook deliveries that are due (queued, and failed ones up for a retry)');

        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command sends what the webhook queue holds: deliveries of
webhooks set to "queued", and failed deliveries whose next attempt is due on the backoff
schedule (1 min, 5 min, 30 min, 2 h, 12 h, 24 h - then given up). The maintenance job runs
the same pass on its own interval; a cron running this every minute makes queued webhooks
near-immediate and retries prompt.

  <info>php %command.full_name%</info>              what is due
  <info>php %command.full_name% --now</info>        everything pending or failed, at once
  <info>php %command.full_name% --test=3</info>     the test event to webhook 3

Exit codes:
  <info>0</info>  the pass ran - failed deliveries are retried on their schedule; with --test the receiver took
     it
  <info>1</info>  with --test the receiver refused or did not answer, an unknown webhook, --test or --limit is
     not a number, or a mistyped option or a missing argument
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $io->title('ConfigBox — Webhooks');

        $test = $input->getOption('test');

        if ($test !== null) {
            if (!ctype_digit((string) $test)) {
                $io->error('--test takes a webhook id.');

                return Command::FAILURE;
            }

            try {
                $delivery = \ConfigboxWebhookHelper::sendTest((int) $test);
            } catch (\KenedoValidationException $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }

            if ($delivery['status'] === \ConfigboxWebhookHelper::STATUS_OK) {
                $io->success('Delivered - the receiver answered ' . $delivery['response_status'] . '.');

                return Command::SUCCESS;
            }

            $io->error('The receiver did not take it - ' . ($delivery['response_status'] ?: 'no answer') . ' ' . $delivery['response_excerpt']);

            return Command::FAILURE;
        }

        $limit = $input->getOption('limit');

        if ($limit !== null && !ctype_digit((string) $limit)) {
            $io->error('--limit takes a number.');

            return Command::FAILURE;
        }

        $report = \ConfigboxWebhookHelper::deliverDue($limit === null ? 200 : (int) $limit, (bool) $input->getOption('now'));

        // One pass at a time (JobLock): another one at work is no fault, it sends what is due
        if (!empty($report['isBusy'])) {
            $io->text('Another pass is at work - nothing was done here.');
            return Command::SUCCESS;
        }

        $io->table(
            ['Attempted', 'Delivered', 'Failed (retry scheduled)', 'Given up'],
            [[$report['attempted'], $report['delivered'], $report['failed'], $report['dead']]]
        );

        if (!$report['attempted']) {
            $io->text('Nothing was due.');
        }

        return Command::SUCCESS;
    }
}
