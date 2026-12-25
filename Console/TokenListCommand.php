<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:token:list` — shows the API tokens that exist, and their state.
 *
 * No secrets and no hashes: nothing here is a credential, so the output is safe to paste into a
 * ticket. The point of the listing is the question asked before revoking one — "which of these is
 * the one nobody uses any more" — which is what `Last used` answers.
 *
 * Mirrors the Joomla wrapper (TokenListCommand) one for one.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class TokenListCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:token:list');
        $this->setDescription('List the ConfigBox API tokens');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command lists every ConfigBox API bearer token with its scopes, expiry and
last use.

  <info>bin/magento %command.name%</info>

<comment>No secret is shown</comment> — only the SHA-256 is stored and this command does not print even that, so the
output carries nothing that could be replayed.

<comment>State</comment> is the effective verdict, not just the stored flag: a token whose expiry has passed reads
<info>expired</info> even though nothing changed in the database. That is what the API enforces, so it is what
the listing shows.

Related: <info>configbox:token:mint</info> issues one, <info>configbox:token:revoke</info> turns one off.

Exit codes:
  <info>0</info>  the list is printed, also when there is no API key
  <info>1</info>  the API keys could not be read, or a mistyped option or a missing argument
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

        try {
            $tokens = \ConfigboxApiTokenHelper::getTokens();
        } catch (\Throwable $e) {
            $io->error('Could not read the API tokens: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->title('ConfigBox API tokens');

        if (!$tokens) {
            $io->text('None. Issue one with <info>configbox:token:mint</info>.');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($tokens as $token) {
            $rows[] = [
                $token->id,
                $token->name,
                $token->scopes,
                $this->describeState($token),
                $token->expires === null ? 'never' : $token->expires,
                $token->last_used === null ? 'never' : $token->last_used,
            ];
        }

        $io->table(['#', 'Name', 'Scopes', 'State', 'Expires (UTC)', 'Last used (UTC)'], $rows);

        return Command::SUCCESS;
    }

    /**
     * The token's effective state, which is not always what the `revoked` column says.
     *
     * Expiry is evaluated rather than reported, so the listing agrees with what the API will
     * actually do with the token.
     *
     * @param object $token A row from ConfigboxApiTokenHelper::getTokens()
     *
     * @return string
     */
    private function describeState(object $token): string
    {
        if ((int)$token->revoked === 1) {
            return 'revoked';
        }

        if (\ConfigboxApiTokenHelper::hasExpired($token)) {
            return 'expired';
        }

        return 'active';
    }
}
