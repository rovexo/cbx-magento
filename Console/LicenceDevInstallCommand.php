<?php

/**
 * @package     ConfigBox
 * @subpackage  com_configbox
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * configbox:licence:dev-install - a full development entitlement from the local licence mock.
 *
 * Thin wrapper; the work is ConfigboxLicense::installDevEntitlement().
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-14, CLI parity).
class LicenceDevInstallCommand extends AbstractConfigboxCommand
{
    protected function configure(): void
    {
        $this->setName('configbox:licence:dev-install');
        $this->addOption('addons', null, InputOption::VALUE_REQUIRED, 'Comma list of the add-ons to license (portal,ai,bom). Default: all three.');
        $this->addOption('remove', null, InputOption::VALUE_NONE, 'Switch the development entitlement off again (licensing not enforced).');
        $this->setDescription('Development sites: install a full licence from the local licence mock');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command gives a DEVELOPMENT site (localhost, *.local, *.test,
*.ddev.site, ...) a signed entitlement with every add-on, complimentary, from the licence mock in
the component's build/licence-mock/ (never part of a release). It points the site's licence server
at that mock, switches the development mode on (the mock's test key is accepted only then) and runs
the first check. From then on the site checks daily against its own mock like a shop would against
the licence server.

Run it once per development site and per worktree slot, with the site's host - the entitlement is
bound to the address:

  <info>HTTP_HOST=cbx-magento.ddev.site bin/magento %command.name%</info>
  <info>HTTP_HOST=cbx-magento.ddev.site bin/magento %command.name% --addons=portal,ai</info>
  <info>HTTP_HOST=cbx-magento.ddev.site bin/magento %command.name% --remove</info>

Exit codes:
  <info>0</info>  installed (or removed)
  <info>1</info>  not a development host, the mock is missing, or the first check failed
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->bootKenedo();

        $io = new SymfonyStyle($input, $output);
        $io->title('CBX — Development licence');

        if ($input->getOption('remove')) {
            \ConfigboxLicense::removeDevEntitlement();
            $io->success('The development entitlement is removed. Licensing is not enforced on this site.');

            return Command::SUCCESS;
        }

        $state = [];
        $addons = $input->getOption('addons');

        if ($addons !== null) {
            $state = \ConfigboxLicense::getDefaultMockState();
            $wanted = array_filter(array_map('trim', explode(',', (string) $addons)));
            $state['addons'] = array_values(array_filter($state['addons'], function ($item) use ($wanted) {
                return in_array($item['id'], $wanted, true);
            }));
        }

        $result = \ConfigboxLicense::installDevEntitlement($state);

        if (!$result['ok']) {
            $io->error($result['code'] . ': ' . $result['message']);

            return Command::FAILURE;
        }

        foreach (\ConfigboxCliHelper::getLicenceStatus() as $line) {
            $io->text($line);
        }

        $io->success($result['message']);

        return Command::SUCCESS;
    }
}
