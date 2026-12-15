<?php

/**
 * @package     ConfigBox
 * @subpackage  com_configbox
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * configbox:licence:status - what the licence says: state, add-ons, last check.
 *
 * Thin wrapper; the work is ConfigboxCliHelper::getLicenceStatus().
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-14, CLI parity).
class LicenceStatusCommand extends AbstractConfigboxCommand
{
    protected function configure(): void
    {
        $this->setName('configbox:licence:status');
        $this->setDescription('Show the CBX licence: state, add-ons, domain role and the last check');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command prints what the stored entitlement says: the licence state,
each add-on (portal, ai, bom) with its source and end date, the domain role, and when the licence
was last checked. It does not call the licence server - use <info>configbox:licence:refresh</info>.

Pass HTTP_HOST when the site's URL matters (the identity is bound to it):

  <info>HTTP_HOST=shop.example.com bin/magento %command.name%</info>

Exit codes:
  <info>0</info>  always (the state is information, not an error)
  <info>1</info>  a mistyped option
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->bootKenedo();

        $io = new SymfonyStyle($input, $output);
        $io->title('CBX — Licence');

        foreach (\ConfigboxCliHelper::getLicenceStatus() as $line) {
            $io->text($line);
        }

        return Command::SUCCESS;
    }
}
