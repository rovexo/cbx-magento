<?php

/**
 * configbox:sampledata:seed — make a dev or demo site hold the unified sample data.
 */

namespace Rovexo\Cbx\Console;

use Rovexo\Cbx\Plugin\Customer\WithoutWelcomeMail;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The Magento way in to ConfigboxCliHelper::seedSampleData(). Parses the options, prints the lines the
 * seeder says and picks the exit code - what is seeded and how is the component's business.
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12). The Magento side of the
// seeding is in KenedoPlatformMagento2's sampleData* hooks (the catalogue products' Magento twins).
class SampleDataSeedCommand extends AbstractConfigboxCommand
{

    protected function configure(): void
    {
        $this->setName('configbox:sampledata:seed');
        $this->addOption(
            'layer',
            null,
            InputOption::VALUE_REQUIRED,
            'Which layer: demo (what a person finds), suite (the E2E fixtures) or all.',
            'demo'
        );

        $this->addOption(
            'section',
            null,
            InputOption::VALUE_REQUIRED,
            'Only these sections, comma-separated: settings, groups, catalog, materials, managers, companies, people, requests, history, documents, invitations, activity, accounts.'
        );

        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Say what would be made, updated or removed and write nothing.'
        );

        $this->addOption(
            'reset',
            null,
            InputOption::VALUE_NONE,
            'First remove the Commerce data the seeder owns in the chosen sections (history, documents, people, requests, invitations, activity), then seed.'
        );

        $this->addOption(
            'report',
            null,
            InputOption::VALUE_NONE,
            'Finish with the inventory: what of the sample data the site holds, counted per kind.'
        );

        $this->addOption(
            'force',
            null,
            InputOption::VALUE_NONE,
            'Seed although the site is not marked as a dev or demo site.'
        );

        $this->setDescription('Seed the unified sample data (catalogue, sales partners, companies, quotes and orders)');

        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command makes this site hold the sample data every CBX dev and demo
site shares - the same on Joomla, WordPress and Magento. The data is declared in the component
(sampledata/definition.php); the reference is docs/testing/sample-data.md.

Two layers:

  demo    a catalogue that shows every feature, customer groups, eight sales partners with
          territories, regional sales managers, companies with people and roles, two years of
          quotes and orders, one document for every state, invitations, agent activity
  suite   the marked fixtures the E2E suites rely on (everything named "E2E...")

It can be run as often as you like: every record is found again by its name, number or e-mail
address, and a second run changes nothing. Dates are relative to the day it runs.

It makes no host users and sets no passwords. The shared accounts (docs/testing/accounts.md) must
exist on the host first; the seeder ties them to their companies and reports any it does not find.
The languages come first: en-GB and de-DE must be installed on the host (a site with en-US gets
the English texts under that tag), and the seeder switches them on in ConfigBox.

It refuses on a site that is not marked as a dev or demo site. On Magento a store in developer mode
counts as one; otherwise set <info>CB_SAMPLE_DATA=1</info> in the environment of the command, or pass
<info>--force</info>. Each catalogue product gets its Magento product (simple, visible, with the
ConfigBox option and its URL in every store view); for a product it makes, the base price goes onto
the Magento product.

  <info>CB_SAMPLE_DATA=1 php %command.full_name%</info>                        the demo layer
  <info>php %command.full_name% --dry-run</info>                               what it would do
  <info>php %command.full_name% --layer=all --report</info>                    both layers, then the inventory
  <info>php %command.full_name% --section=companies,people</info>              only these sections
  <info>php %command.full_name% --section=history --reset</info>               write the two years again, ending today

<info>--reset</info> removes only what the seeder made of the things that pile up or go stale: the
generated history, the fixed documents, people, requests, invitations and activity entries. It
never removes a product, a customer group, a company or a manager.

Exit codes:
  <info>0</info>  done, also when nothing had to change
  <info>1</info>  refused (the site is not marked as dev or demo), an unknown layer or section, a section failed,
     no sample data on this install (a release package), or a mistyped option or a missing argument
  <info>2</info>  done, but something was skipped (an account the host does not know)
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $io->title('ConfigBox — Sample Data');

        WithoutWelcomeMail::$active = true;

        try {
            $report = \ConfigboxCliHelper::seedSampleData([
                'layer'   => (string) $input->getOption('layer'),
                'section' => (string) $input->getOption('section'),
                'dryRun'  => (bool) $input->getOption('dry-run'),
                'reset'   => (bool) $input->getOption('reset'),
                'report'  => (bool) $input->getOption('report'),
                'force'   => (bool) $input->getOption('force'),
                'onLine'  => function ($level, $text) use ($io) {
                    switch ($level) {
                        case 'title':
                            $io->section($text);
                            break;
                        case 'error':
                            $io->writeln('<error>' . $text . '</error>');
                            break;
                        case 'warning':
                        case 'note':
                            $io->writeln('<comment>' . $text . '</comment>');
                            break;
                        default:
                            $io->writeln($text);
                    }
                },
            ]);
        } catch (\Throwable $e) {
            $io->error('The sample data could not be seeded: ' . $e->getMessage());

            return Command::FAILURE;
        } finally {
            WithoutWelcomeMail::$active = false;
        }

        if (!empty($report['inventory'])) {
            $io->section('On this site now');
            $io->writeln(\ConfigboxCliHelper::describeSampleDataInventory($report['inventory']));
        }

        $io->newLine();

        $code = \ConfigboxCliHelper::sampleDataExitCode($report);
        $summary = \ConfigboxCliHelper::describeSampleDataResult($report);

        if ($code === 1) {
            $io->error($summary);
        } elseif ($code === 2) {
            $io->warning($summary);
        } else {
            $io->success($summary);
        }

        return $code;
    }
}
