<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:client:create` — sets up a machine client: a purchasing system or an unattended agent
 * that buys for ONE customer with nobody at a browser to click "Allow".
 *
 * A customer's own assistant registers itself and is approved by the customer on the consent screen.
 * A machine cannot do that, so the store sets it up here, bound to the customer it buys for, and the
 * machine then fetches short-lived access tokens with its id and secret (OAuth client_credentials).
 *
 * @since  3.8.43
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class ClientCreateCommand extends AbstractConfigboxCommand
{

    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:client:create');
        $this->addArgument(
            'name',
            InputArgument::OPTIONAL,
            'What this client is, e.g. "ACME purchasing system". The customer sees it on their account page.'
        );
        $this->addOption(
            'for-customer',
            null,
            InputOption::VALUE_REQUIRED,
            'The ConfigBox customer id the client buys for.'
        );
        $this->addOption(
            'scope',
            's',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'A storefront scope: storefront:read, storefront:write (carts and quotes), storefront:order '
                . '(binding purchases). Repeat for several. Default: storefront:write.'
        );
        $this->addOption(
            'order-limit',
            null,
            InputOption::VALUE_REQUIRED,
            'What it may order by itself, net per order, in the base currency. A larger order is parked '
                . 'until a person approves it. Default: no limit of its own.'
        );
        $this->addOption(
            'revoke',
            null,
            InputOption::VALUE_REQUIRED,
            'Turn a machine client off instead of creating one: pass its client id.'
        );
        $this->setDescription('Set up a machine client that buys for one customer (OAuth client_credentials)');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command sets up a machine client for one customer.

  <info>bin/magento %command.name% "ACME purchasing" --for-customer=42 --scope=storefront:order --order-limit=5000</info>

<comment>THE SECRET IS SHOWN ONCE.</comment> Only its hash is kept. The client then asks for access tokens itself:

  <info>curl -d grant_type=client_credentials -d client_id=cbxm_… -d client_secret=… https://example.com/cbx-api/oauth/token</info>

Each access token lasts an hour and shops as that customer, with that customer's prices. An order
above <info>--order-limit</info> is not refused: it is parked as a quote and the customer (or their
company's approvers) decide.

  <info>bin/magento %command.name% --revoke=cbxm_…</info>   turns the client and its tokens off.

Exit codes:
  <info>0</info>  the client is set up (client id and secret printed last), or turned off with --revoke
  <info>1</info>  there is no such client to turn off, the client could not be set up (an unknown customer or
     scope, a missing name or --for-customer), or a mistyped option or a missing argument
  <info>2</info>  AI agents, procurement and API is not part of the CBX licence (one stderr line addon_required: ai)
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

        $revoke = (string) $input->getOption('revoke');

        if ($revoke !== '') {
            if (\ConfigboxOauthHelper::revokeMachineClient($revoke) === false) {
                $io->error('There is no machine client "' . $revoke . '".');

                return Command::FAILURE;
            }

            $io->success('Machine client ' . $revoke . ' is turned off, and so are its access tokens.');

            return Command::SUCCESS;
        }

        $scopes = (array) $input->getOption('scope');

        if (!$scopes) {
            $scopes = [\ConfigboxApiTokenHelper::scope(\ConfigboxApiTokenHelper::AREA_STOREFRONT, \ConfigboxApiTokenHelper::LEVEL_WRITE)];
        }

        try {
            $client = \ConfigboxOauthHelper::createMachineClient(
                (string) $input->getArgument('name'),
                (int) $input->getOption('for-customer'),
                $scopes,
                $input->getOption('order-limit')
            );
        } catch (\Throwable $e) {
            $io->error('Could not create the client: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->success('Machine client "' . $client['client_name'] . '" created.');

        $rows = [
            ['Buys for customer' => '#' . (int) $client['cb_user_id']],
            ['Scopes' => implode(', ', $client['scopes'])],
            ['Orders alone up to' => $client['order_limit_net'] === null ? 'no limit of its own' : number_format((float) $client['order_limit_net'], 2, '.', '') . ' net per order'],
            ['Token endpoint' => \ConfigboxOauthHelper::getEndpoint('token')],
        ];

        $io->definitionList(...$rows);

        // Two plain lines last, so a script can take them: the id, then the secret.
        $io->writeln('<comment>Copy the secret now — it cannot be shown again:</comment>');
        $io->writeln('');
        $output->writeln($client['client_id']);
        $output->writeln($client['client_secret']);

        return Command::SUCCESS;
    }
}
