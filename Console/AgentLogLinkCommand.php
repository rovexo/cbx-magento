<?php

/**
 * configbox:agentlog:link — link earlier agent activity to the quotes and orders it led to.
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs again what the 3.8.96 update did once: every quote and order an agent made gets the entries
 * that led to it. New quotes and orders are linked as they are made; this is for the history.
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-13, CLI parity).
class AgentLogLinkCommand extends AbstractConfigboxCommand
{

    protected function configure(): void
    {
        $this->setName('configbox:agentlog:link');
        $this->setDescription('Link earlier agent activity to the quotes and orders it led to');

        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command links the agent activity log's entries to the quote or order
they led to: the configuration's start, each selection, the cart changes and the product look-ups of
the same agent before it requested the quote or placed the order. The back office's quote and order
screens and the customer's quote and order pages open the list narrowed to those entries.

New quotes and orders are linked when they are made, and the 3.8.96 update linked the history once.
Run this after restoring an older log, or when the update reported that linking failed. It changes
nothing that is linked already.

  <info>php %command.full_name%</info>

Exit codes:
  <info>0</info>  done, also when there was nothing to link
  <info>1</info>  the entries could not be linked
  <info>2</info>  AI agents, procurement and API is not part of the CBX licence (one stderr line addon_required: ai)
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $io->title('ConfigBox — Agent Activity');

        try {
            $report = \ConfigboxCliHelper::linkAgentLog();
        } catch (\Throwable $e) {
            $io->error('The agent activity could not be linked: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->success($report['entries'] . ' quotes and orders looked at, ' . $report['links'] . ' links written.');

        return Command::SUCCESS;
    }
}
