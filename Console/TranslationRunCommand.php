<?php

namespace Rovexo\Cbx\Console;

use Rovexo\CbxCore\Catalog\Translation\BackgroundTranslation;
use Rovexo\CbxCore\Cbx;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:translation:run` — goes on with the translations of the catalogue somebody started under Languages.
 *
 * Thin Magento wrapper over Catalog\Translation\BackgroundTranslation::run(). Magento's own cron does not need it: the
 * job rides on cron:run through Cron/RunDueJobs (ScheduledJobs::TRANSLATION). It is for a run by hand, and for a store
 * that wants the job on a line of its own. Mirrors the Joomla wrapper (TranslationRunCommand).
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class TranslationRunCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:translation:run');
        $this->setDescription('Go on translating the catalogue with the AI of the store');
        $this->addOption(
            'seconds',
            null,
            InputOption::VALUE_REQUIRED,
            'Stop after this many seconds. What is left comes with the next run.',
            '240'
        );
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command goes on with the translations somebody started under Languages. It uses the AI
model of the store, which its provider bills by tokens. What your own AI agent translates is left to the agent.

Magento's cron (bin/magento cron:run) runs it by itself every five minutes while a translation is going on, so a store
needs no line of its own for it:

  <info>bin/magento %command.name%</info>

Exit codes:
  <info>0</info>  done, also when nothing was due or a translation was paused (the Languages screen says why)
  <info>1</info>  the run failed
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
        $io->title('CBX — Translation of the catalogue');

        $this->bootKenedo();

        try {
            $report = Cbx::get(BackgroundTranslation::class)->run(null, max(1, (int) $input->getOption('seconds')));
        } catch (\Throwable $e) {
            $io->error('Translating failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        if ($report['languages'] === []) {
            $io->success('Nothing is to be translated now.');
            return Command::SUCCESS;
        }

        foreach ($report['messages'] as $language => $message) {
            $io->warning($language . ': ' . $message);
        }

        $io->success(sprintf(
            '%s: %d text(s) translated, %d left out.',
            implode(', ', $report['languages']),
            $report['stored'],
            $report['failed']
        ));

        return Command::SUCCESS;
    }
}
