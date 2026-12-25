<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:token:revoke` — turns one API token off, immediately and permanently.
 *
 * The row is flagged rather than deleted, so the answer to "what was token #7 and when did we kill
 * it" survives. That question is asked after an incident, which is exactly when destroying the
 * evidence is least helpful.
 *
 * Mirrors the Joomla wrapper (TokenRevokeCommand) one for one.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class TokenRevokeCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:token:revoke');
        $this->addArgument(
            'id',
            InputArgument::REQUIRED,
            'The token number, as shown by configbox:token:list.'
        );
        $this->setDescription('Revoke a ConfigBox API token');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command turns one API bearer token off. It takes effect on the next request;
there is no cache to clear.

  <info>bin/magento %command.name% 7</info>

<comment>There is no un-revoke.</comment> A revoked token stays revoked — issue a new one with <info>configbox:token:mint</info>.
The row is kept rather than deleted so the audit trail survives; <info>configbox:token:list</info> keeps showing
it, marked <info>revoked</info>.

Run <info>configbox:token:list</info> first if you are not sure which number is which.

Exit codes:
  <info>0</info>  the API key is turned off
  <info>1</info>  there is no API key with that number, or a mistyped option or a missing argument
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

        $this->bootKenedo();

        $id = (int)$input->getArgument('id');

        try {
            // The back office's Revoke and the MCP tool cbx_revoke_api_key run the same function.
            $result = \ConfigboxApiTokenHelper::revokeAsStore($id);
        } catch (\Throwable $e) {
            $io->error('Could not revoke API key #' . $id . ': ' . $e->getMessage());

            return Command::FAILURE;
        }

        if (!$result['revoked']) {
            $io->note('API key #' . $id . ' did not work any more (revoked or expired) - nothing changed.');

            return Command::SUCCESS;
        }

        $io->success('API key #' . $id . ' is revoked. It stops working on the next request.'
            . ($result['endedSystemAccess'] ? ' It was the key of a system access: the access has ended and the customer was told.' : ''));

        return Command::SUCCESS;
    }
}
