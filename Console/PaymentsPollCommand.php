<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:payments:poll` — re-asks providers about pending payments.
 *
 * Thin Magento wrapper over ConfigboxPaymentService::pollPending(): the no-customer backstop for
 * payments whose browser return was lost or whose webhook never arrived. Mirrors the Joomla wrapper
 * (PaymentsPollCommand).
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class PaymentsPollCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:payments:poll');
        $this->setDescription('Poll providers about pending payments (lost-return/webhook recovery)');
        $this->addOption('minutes', null, InputOption::VALUE_REQUIRED, 'Only payments last updated at least this many minutes ago', '30');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Safety cap per run', '50');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command re-asks every poll-capable payment provider (Stripe, Mollie,
PayPal) about its pending payments, settling or failing them from the provider's own answer. It is
the no-customer backstop for payments whose browser return was lost or whose webhook never arrived —
run it from cron:

  <info>bin/magento %command.name% --minutes=30</info>

Providers without polling support are skipped (their webhook or the admin ledger remains the path).
Every outcome is amount-verified and recorded on the payment's timeline like any other channel.

Exit codes:
  <info>0</info>  the payments were asked about, also when none was due
  <info>1</info>  the sweep failed, or a mistyped option or a missing argument
HELP
        );
    }

    /**
     * Executes the command.
     *
     * @param InputInterface  $input  The console input.
     * @param OutputInterface $output The console output.
     *
     * @return int The command exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('CBX — Payments Poll Sweep');

        $this->bootKenedo();

        try {
            $results = \ConfigboxPaymentService::pollPending(
                (int)$input->getOption('minutes'),
                (int)$input->getOption('limit')
            );
        } catch (\Throwable $e) {
            $io->error('The poll sweep failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        if (count($results) === 0) {
            $io->success('No pollable pending payments due.');

            return Command::SUCCESS;
        }

        $moved = 0;

        foreach ($results as $row) {
            $line = sprintf('payment %d (order %d, %s): %s -> %s', $row['id'], $row['order_id'], $row['provider'], $row['from'], $row['to']);

            if ($row['from'] !== $row['to']) {
                $moved++;
                $io->writeln('<info>' . $line . '</info>');
            } else {
                $io->writeln($line);
            }
        }

        $io->success(sprintf('%d payment(s) polled, %d changed state.', count($results), $moved));

        return Command::SUCCESS;
    }
}
