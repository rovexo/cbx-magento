<?php

/**
 * @package     ConfigBox
 * @subpackage  com_configbox
 *
 * @copyright   Copyright Rovexo
 * @license     https://www.cbx-configurator.com/en/terms
 */

namespace Rovexo\Cbx\Console;

use Rovexo\CbxCore\Api\Keys\ServerKey;
use Rovexo\CbxCore\Cbx;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `cbx:key:server` - shows whether the server key works, and replaces it.
 *
 * @since  4.2.0
 */
class KeyServerCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('cbx:key:server');
        $this->addOption('reset', null, InputOption::VALUE_NONE, 'Make a new server key with every permission; the old one stops working.');
        $this->setDescription('Check the server key, or replace it with --reset');
        $this->setHelp(
            <<<'HELP'
Every command runs with a key: the one in the environment variable <info>CBX_KEY</info>, or the <info>server key</info> of this
installation. The server key is kept in a file in CBX's private data folder. The API refuses it.

  <info>bin/magento %command.name%</info>            says whether it works
  <info>bin/magento %command.name% --reset</info>    makes a new one

Reset it when the file is lost, when the database was copied from another site, or when somebody saw the key. This
command works without a key, and every reset is logged. A new server key holds every permission.

The key itself is not shown. Only the users of this server who may read the file can use it.

Exit codes:
  <info>0</info>  the server key works, or a new one was made
  <info>1</info>  it does not work, or the file could not be written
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

        $serverKey = Cbx::get(ServerKey::class);

        try {
            if ($input->getOption('reset')) {
                $io->success('The server key was replaced: it is key #' . $serverKey->reset() . ' now, with every permission.');

                return Command::SUCCESS;
            }

            if (!$serverKey->wasMade()) {
                $serverKey->makeFirst();
            }
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $key = $serverKey->find();

        if ($key === null) {
            $io->error('The server key does not work: its file is missing or cannot be read, or it belongs to another database. Make a new one with --reset.');

            return Command::FAILURE;
        }

        $io->success('The server key works: it is key #' . $key->int('id') . ($key->int('holds_everything') === 1 ? ', with every permission.' : ', with ' . str_replace(',', ', ', $key->string('scopes')) . '.'));

        return Command::SUCCESS;
    }
}
