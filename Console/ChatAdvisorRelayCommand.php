<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:chatadvisor:relay` — sends vendor-stakeholder recommendations to the vendor.
 *
 * Thin Magento wrapper over ConfigboxChatVendorRelayHelper::relayPending(). The scheduled analysis
 * sweep relays automatically when the setting is on; this command exists for running it by hand and
 * for `--dry-run`, which prints the exact envelope WITHOUT sending or stamping — the way to see what
 * would leave the site before opting in. Mirrors the Joomla wrapper (ChatAdvisorRelayCommand).
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ChatAdvisorRelayCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:chatadvisor:relay');
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Collect and print the envelope as JSON without sending anything or stamping relayed_at.'
        );
        $this->setDescription('Send vendor-stakeholder recommendations to the vendor\'s collection endpoint');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command sends every vendor recommendation that is new or changed since its
last transmission to the endpoint configured in the AI settings (<comment>ai_vendor_relay_url</comment>). The
scheduled analysis sweep does this automatically when <comment>ai_vendor_relay</comment> is on; run it by hand
after flipping the setting, or to see what WOULD be sent:

  <info>bin/magento %command.name% --dry-run</info>

Dry-run prints the exact versioned envelope (schemaVersion, install identity - a licence-key
HASH, never the key - and the recommendations with their evidence quotes) without sending or
stamping. It works even while the relay setting is off, so an operator can inspect the payload
before opting in.

Exit codes:
  <info>0</info>  sent, nothing was due, the relay is off, a --dry-run, or the endpoint asked to wait
  <info>1</info>  the endpoint refused the batch or could not be reached (it is retried on the next run), or a
     mistyped option or a missing argument
  <info>2</info>  AI agents, procurement and API is not part of the CBX licence (one stderr line addon_required: ai)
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

        $this->bootKenedo();

        if ($input->getOption('dry-run')) {
            $result = \ConfigboxChatVendorRelayHelper::relayPending(true);

            if ($result['due'] === 0) {
                $io->success('Nothing due - every vendor recommendation is already relayed and unchanged.');

                return Command::SUCCESS;
            }

            $output->writeln((string) json_encode($result['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            $inFirst = count($result['payload']['recommendations']);
            $io->note($result['due'] . ' recommendation(s) due'
                . (($inFirst < $result['due']) ? '; above is the first request (' . $inFirst . ' of them) - the rest go in further requests of the same run' : '')
                . '. Nothing was sent, nothing was stamped.');

            // Whether the quotes above are real or nulled is the one thing a reader cannot tell
            // from the JSON alone - a recommendation whose evidence never carried a quote looks
            // identical to one the switch stripped.
            $io->note(\ConfigboxChatVendorRelayHelper::sendsVerbatim()
                ? 'Visitor quotes ARE included ("Include the visitor quotes" is on).'
                : 'Visitor quotes are stripped - every evidence quote above is null.');

            return Command::SUCCESS;
        }

        if (!\ConfigboxChatVendorRelayHelper::isEnabled()) {
            $io->warning('The vendor relay is off (AI settings: "Send vendor recommendations to the software vendor"). Use --dry-run to preview the payload anyway.');

            return Command::SUCCESS;
        }

        // Through the jobs registry, which records the run - the same relayPending() underneath.
        $result = \ConfigboxScheduledJobsHelper::runVendorRelay();

        if ($result['due'] === 0) {
            $io->success('Nothing due - every vendor recommendation is already relayed and unchanged.');

            return Command::SUCCESS;
        }

        if ($result['deferredUntil'] !== null) {
            $io->note('Waiting: the vendor\'s endpoint was busy or unreachable on the last attempt. The next attempt is after '
                . $result['deferredUntil'] . ' (UTC); ' . $result['due'] . ' recommendation(s) are due.');

            return Command::SUCCESS;
        }

        if ($result['error'] !== null) {
            if ($result['sent'] > 0) {
                $io->note($result['sent'] . ' recommendation(s) were delivered before the failure.');
            }

            $io->error('Relay failed: ' . $result['error']);

            return Command::FAILURE;
        }

        $io->success('Relayed ' . $result['sent'] . ' recommendation(s)'
            . (\ConfigboxChatVendorRelayHelper::sendsVerbatim() ? ' with' : ' without') . ' the visitor quotes.');

        if ($result['rejected'] > 0) {
            $io->warning($result['rejected'] . ' recommendation(s) were refused by the vendor\'s endpoint. They are logged with the reason and not sent again until they change.');
        }

        $left = \ConfigboxChatVendorRelayHelper::countDue();

        if ($left > 0) {
            $io->note($left . ' recommendation(s) still due - a run sends at most a few requests; the next run continues.');
        }

        // Rows whose last attempt failed - including ones from earlier runs that this batch did
        // not cover. "The run worked" and "nothing is stuck" are different statements.
        $failed = \ConfigboxChatVendorRelayHelper::countFailed();

        if ($failed > 0) {
            $io->warning($failed . ' recommendation(s) are on a failed last attempt. They stay due and are retried on the next run.');
        }

        return Command::SUCCESS;
    }
}
