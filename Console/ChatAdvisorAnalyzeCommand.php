<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:chatadvisor:analyze` — writes lessons-learned reviews for chat advisor conversations.
 *
 * Thin Magento wrapper over ConfigboxChatAdvisorHelper::analyzeIdleConversations(). Meant for cron:
 * every idle, unanalyzed conversation gets one Claude call producing the compact review the
 * analysis agent later reads in bulk. Mirrors the Joomla wrapper (ChatAdvisorAnalyzeCommand).
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ChatAdvisorAnalyzeCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:chatadvisor:analyze');
        $this->addOption(
            'idle-minutes',
            null,
            InputOption::VALUE_REQUIRED,
            'Only conversations without a turn for this long are analyzed (an active one would get a premature review).',
            '30'
        );
        $this->addOption(
            'max',
            null,
            InputOption::VALUE_REQUIRED,
            'Conversations per run — the lid on API spend. Visitor conversations and agent sessions count together.',
            '20'
        );
        $this->addOption(
            'source',
            null,
            InputOption::VALUE_REQUIRED,
            'Whose to analyze: human (conversations visitors had with the store\'s assistant), agent (sessions of customers\' own AI agents) or both.',
            'both'
        );
        $this->setDescription('Review finished assistant conversations and agent sessions and write what they teach');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command reviews finished chat advisor conversations: one Claude call per
conversation over the full transcript and tool trace, producing a compact lessons-learned text with
the capability wishes judged in context. The review lands on the conversation row (visible in the
admin journal and readable through the MCP <comment>chat-conversation</comment> entity) and in the cumulative
<comment>custom_chatadvisor_lessons.log</comment> stream.

  <info>bin/magento %command.name%</info>
  <info>bin/magento %command.name% --idle-minutes=60 --max=50</info>
  <info>bin/magento %command.name% --source=agent --max=5</info>

<comment>--source</comment> picks whose are reviewed: <comment>human</comment> - the conversations visitors had with the store's
assistant; <comment>agent</comment> - the sessions of customers' own AI agents (what was refused, where the agent
went in circles, the feedback it gave and the problems it reported); <comment>both</comment> (default). An agent
session is reviewed only when it has something to say - a refusal, a failure, a dead end, a report or
feedback. Agent sessions need the API key only, not the store's own assistant to be switched on.

Run it from cron. A conversation is analyzed once; re-analysis happens only from the admin journal's
detail page (the Re-analyze button).

Exit codes:
  <info>0</info>  ran, also when nothing was due, the assistant is not set up or another run is still going
  <info>1</info>  at least one review failed (the CBX error log has the details), or a mistyped option or a
     missing argument
  <info>2</info>  --source is not human, agent or both
HELP
        );
    }

    /**
     * Executes the command.
     *
     * @param   InputInterface   $input   The console input.
     * @param   OutputInterface  $output  The console output.
     *
     * @return  integer  The command exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo();

        $asked = strtolower(trim((string) $input->getOption('source')));

        if (!in_array($asked, ['both', 'human', 'agent'], true)) {
            $io->error('--source must be human, agent or both.');

            return Command::INVALID;
        }

        // Visitor conversations need the store's assistant to be on, agent sessions only the key.
        $source = \ConfigboxAgentJournalHelper::resolveAnalysisSource($asked);

        if ($source === null) {
            $io->warning('The chat advisor is not configured on this site (data/store/private/settings/chatadvisor.json) - nothing to do.');

            return Command::SUCCESS;
        }

        if ($source !== $asked) {
            $io->note('The store\'s own assistant is switched off, so only agent sessions are reviewed.');
        }

        $result = \ConfigboxChatAdvisorHelper::analyzeIdleConversations(
            max(0, (int) $input->getOption('idle-minutes')),
            max(1, (int) $input->getOption('max')),
            null,
            $source
        );

        // One run at a time: the sweep takes a lock, and a run that finds it taken does nothing.
        if (isset($result['skipped']) && $result['skipped'] === 'running') {
            $io->note('Another analysis run is still going - this one did nothing.');

            return Command::SUCCESS;
        }

        if (!count($result['analyzed']) && !count($result['failed'])) {
            $io->success('No idle, unanalyzed conversations due.');

            return Command::SUCCESS;
        }

        if (count($result['analyzed'])) {
            $io->success('Analyzed: ' . implode(', ', $result['analyzed']));
        }

        if (count($result['failed'])) {
            $io->error('Failed: ' . implode(', ', $result['failed']) . ' (details in the CBX error log)');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
