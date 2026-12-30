<?php

/**
 * @package     ConfigBox
 * @subpackage  com_configbox
 *
 * @copyright   Copyright Rovexo
 * @license     https://www.cbx-configurator.com/en/terms
 */

namespace Rovexo\Cbx\Console;

use Rovexo\CbxCore\Api\Keys\KeyCommands;
use Rovexo\CbxCore\Cbx;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `cbx:key:list` - shows the keys, without anything that could be used.
 *
 * @since  4.2.0
 */
class KeyListCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('cbx:key:list');
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Also the keys that were revoked or have expired.');
        $this->setDescription('List the keys: what each may do, for whom, and when it was last used');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command lists the keys that work, and with <info>--all</info> the ended ones too.

  <info>bin/magento %command.name%</info>

<comment>No key is shown</comment> - CBX keeps only a fingerprint. A personal key "without rights" does nothing at the moment,
because its owner may not open CBX any more.

Related: <info>cbx:key:create</info> makes one, <info>cbx:key:revoke</info> ends one.

Exit codes:
  <info>0</info>  the list is printed, also when there is no key
  <info>1</info>  the keys could not be read, or a mistyped option
  <info>3</info>  the key this command runs with does not hold connections:view
HELP
        );
    }

    /**
     * @param   InputInterface   $input   The console input.
     * @param   OutputInterface  $output  The console output.
     *
     * @return  integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo();

        try {
            $keys = Cbx::get(KeyCommands::class)->getList((bool) $input->getOption('all'));
        } catch (\Throwable $e) {
            $io->error('Could not read the keys: ' . $e->getMessage());

            return Command::FAILURE;
        }

        if (!$keys) {
            $io->text('There is no key. <info>cbx:key:create</info> makes one.');

            return Command::SUCCESS;
        }

        $io->table(
            ['#', 'Name', 'Kind', 'For', 'Permissions', 'State', 'Expires (UTC)', 'Last used (UTC)'],
            array_map(static function (array $key): array {
                $key['permissions'] = wordwrap($key['permissions'], 44, "\n");

                return array_values($key);
            }, $keys)
        );

        return Command::SUCCESS;
    }
}
