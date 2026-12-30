<?php
/**
 * @package     ConfigBox
 * @subpackage  com_configbox
 *
 * @copyright   Copyright Rovexo
 * @license     https://www.cbx-configurator.com/en/terms
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:customization:check` — does the customization folder still fit this version of ConfigBox?
 *
 * Thin wrapper over ConfigboxCliHelper::checkCustomization() / describeCustomizationCheck(), so it says the
 * same as Joomla's command. The folder of a Magento shop is view/customizations/ of Rovexo_CbxCustomizations; the
 * module's own code around it (blocks, plugins, view models) is read with --dir=<module folder>.
 *
 * @since  4.2.0
 */
class CustomizationCheckCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:customization:check');
        $this->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Another customization folder to check, instead of this site\'s.');
        $this->addOption('notes', null, InputOption::VALUE_NONE, 'Also list what still works under an old name.');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'The findings as JSON, for comparing two versions.');

        $this->setDescription('Check that the customization folder fits this version of ConfigBox');

        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command reads the customization folder and the component as source
and says what in the folder no longer fits. Nothing of the folder is loaded or run, so a folder that
would stop the site can be checked - before an update goes live, on a copy.

  <info>error</info>    stops working with this version: a method that is gone, a signature that no longer fits
  <info>warning</info>  works now and will not with a later version, or hides something new of the component
  <info>note</info>     works under an old name that has a new one (listed with --notes)

  <info>bin/magento %command.name%</info>                    this site's customization folder
  <info>bin/magento %command.name% --notes</info>            with the notes
  <info>bin/magento %command.name% --dir=/path/to/folder</info>   another folder, against this site's component:
      the whole customizations module, a theme, or a folder still under its old name
  <info>bin/magento %command.name% --json</info>             the findings as JSON

Exit codes:
  <info>0</info>  no errors
  <info>1</info>  errors (named in the output), or the folder is not there
HELP
        );
    }

    /**
     * Runs the command.
     *
     * @param   InputInterface   $input   The input to inject into the command.
     * @param   OutputInterface  $output  The output to inject into the command.
     *
     * @return  integer  The command exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $json = (bool) $input->getOption('json');

        // Without the updates: the check is for before an update too, and reads files only
        $this->bootKenedo(false);

        try {
            $report = \ConfigboxCliHelper::checkCustomization($input->getOption('dir'));
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return 1;
        }

        if ($json) {
            $output->writeln((string) json_encode($report->getFindings(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $io->title('ConfigBox — Customization Folder');
            $this->renderLines($io, \ConfigboxCliHelper::describeCustomizationCheck($report, (bool) $input->getOption('notes')));
        }

        return $report->hasErrors() ? 1 : 0;
    }
}
