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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `cbx:key:revoke` - ends a key.
 *
 * @since  4.2.0
 */
class KeyRevokeCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('cbx:key:revoke');
        $this->addArgument('id', InputArgument::REQUIRED, 'The number of the key, from cbx:key:list.');
        $this->setDescription('End a key: it stops working on the next request');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command ends a key. It cannot be taken back: make a new one with <info>cbx:key:create</info>.

  <info>bin/magento %command.name% 7</info>

The server key is not ended here but replaced: <info>cbx:key:server --reset</info>.

Exit codes:
  <info>0</info>  the key has ended
  <info>1</info>  there is no key with that number, it is the server key, or a missing argument
  <info>3</info>  the key this command runs with does not hold connections:manage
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

        $id = (int) $input->getArgument('id');

        try {
            if (Cbx::get(ServerKey::class)->isInUse($id)) {
                $io->error('Key #' . $id . ' is the server key, which the commands run with. Replace it with cbx:key:server --reset.');

                return Command::FAILURE;
            }

            $result = \ConfigboxApiTokenHelper::revokeAsStore($id);
        } catch (\Throwable $e) {
            $io->error('Could not end key #' . $id . ': ' . $e->getMessage());

            return Command::FAILURE;
        }

        if (!$result['revoked']) {
            $io->note('Key #' . $id . ' did not work any more - nothing changed.');

            return Command::SUCCESS;
        }

        $io->success('Key #' . $id . ' has ended. It stops working on the next request.'
            . ($result['endedSystemAccess'] ? ' It was the key of a system access: the access has ended and the customer was told.' : ''));

        return Command::SUCCESS;
    }
}
