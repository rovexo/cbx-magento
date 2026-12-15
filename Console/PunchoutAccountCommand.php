<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:punchout:account` — sets up, lists and turns off PunchOut accounts.
 *
 * A PunchOut account is what a purchasing system (SAP Ariba, Coupa, SAP SRM ...) signs in with to
 * send its users into the shop. It is bound to one shop customer: whoever arrives shops as that
 * customer, with that customer's prices, and the cart goes back to the purchasing system instead of
 * being checked out.
 *
 * @since  3.8.43
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class PunchoutAccountCommand extends AbstractConfigboxCommand
{

    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:punchout:account');
        $this->addArgument(
            'identity',
            InputArgument::OPTIONAL,
            'What the purchasing system signs in as: the USERNAME (OCI) or the sender identity (cXML). '
                . 'Omit to list the accounts.'
        );
        $this->addOption(
            'protocol',
            null,
            InputOption::VALUE_REQUIRED,
            'oci or cxml.',
            'oci'
        );
        $this->addOption(
            'for-customer',
            null,
            InputOption::VALUE_REQUIRED,
            'The ConfigBox customer id whoever arrives shops as.'
        );
        $this->addOption(
            'title',
            null,
            InputOption::VALUE_REQUIRED,
            'What the account is, for your own listing, e.g. "ACME Ariba". Default: the identity.'
        );
        $this->addOption(
            'secret',
            null,
            InputOption::VALUE_REQUIRED,
            'The password (OCI) or shared secret (cXML). Default: one is made and shown once.'
        );
        $this->addOption(
            'revoke',
            null,
            InputOption::VALUE_REQUIRED,
            'Turn an account off instead of creating one: pass its id from the listing.'
        );
        $this->addOption(
            'new-secret',
            null,
            InputOption::VALUE_REQUIRED,
            'Give an account a new secret instead of creating one: pass its id from the listing. Shown once.'
        );
        $this->addOption(
            'overlap',
            null,
            InputOption::VALUE_REQUIRED,
            'With --new-secret: how many hours the old secret keeps working (0, or 1 to 168), so the purchasing system can be switched over without a gap.',
            '0'
        );
        $this->setDescription('Set up, list or turn off PunchOut accounts (OCI / cXML) for purchasing systems');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command manages the accounts purchasing systems sign in with.

  <info>bin/magento %command.name%</info>                               lists the accounts
  <info>bin/magento %command.name% acme --for-customer=42</info>        an OCI account
  <info>bin/magento %command.name% acme-ariba --protocol=cxml --for-customer=42</info>
  <info>bin/magento %command.name% --revoke=3</info>                    turns account 3 off
  <info>bin/magento %command.name% --new-secret=3 --overlap=24</info>   a new secret; the old one works 24 hours more

<comment>THE SECRET IS SHOWN ONCE.</comment> Only its hash is kept.

The same is in the back office (Commerce > PunchOut and purchase orders: New PunchOut account, Revoke,
New secret) and in the MCP tools cbx_create_punchout_account, cbx_list_punchout_accounts,
cbx_revoke_punchout_account and cbx_new_punchout_secret. An account a customer set up with a system
access is ended or given a new secret under System accesses instead, so the customer is told.

What to enter in the purchasing system:

  OCI    catalogue URL  https://example.com/cbx-api/punchout/oci
         parameters     USERNAME, PASSWORD (the system adds HOOK_URL itself)
  cXML   setup URL      https://example.com/cbx-api/punchout/cxml
         sender         the identity, with the secret as SharedSecret

Whoever arrives shops as the customer given with <info>--for-customer</info> - that customer's group
decides the prices. The cart page then offers "Transfer cart to purchasing system" instead of a checkout.

Exit codes:
  <info>0</info>  the account is set up (id and secret printed last), the list is printed, the account is
     turned off, or it has a new secret (id and secret printed last)
  <info>1</info>  there is no such account that is still on, it belongs to a system access, the account could
     not be set up, or a mistyped option or a missing argument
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
            try {
                \ConfigboxPunchoutHelper::endAccount((int) $revoke);
            } catch (\KenedoValidationException $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }

            $io->success('PunchOut account ' . (int) $revoke . ' is turned off.');

            return Command::SUCCESS;
        }

        $renew = (string) $input->getOption('new-secret');

        if ($renew !== '') {
            try {
                $renewed = \ConfigboxPunchoutHelper::renewSecret((int) $renew, 3600 * max(0, (int) $input->getOption('overlap')));
            } catch (\KenedoValidationException $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }

            $io->success('PunchOut account "' . $renewed['identity'] . '" has a new secret.'
                . ($renewed['previousUntil'] ? ' The old one works until ' . $renewed['previousUntil'] . '.' : ' The old one no longer works.'));
            $io->writeln('<comment>Copy the secret now — it cannot be shown again:</comment>');
            $io->writeln('');
            $output->writeln((string) $renewed['id']);
            $output->writeln($renewed['secret']);

            return Command::SUCCESS;
        }

        $identity = (string) $input->getArgument('identity');

        if ($identity === '') {
            $rows = [];

            foreach (\ConfigboxPunchoutHelper::listAccounts() as $account) {
                $rows[] = [
                    $account['id'],
                    $account['protocol'],
                    $account['identity'],
                    $account['title'],
                    '#' . $account['customerId'] . ($account['customer'] !== '' ? ' ' . $account['customer'] : ''),
                    $account['state'],
                    $account['lastUsed'] ?? 'never',
                    $account['systemAccessId'] ? '#' . $account['systemAccessId'] . ' ' . $account['systemAccessName'] : '',
                ];
            }

            if (!$rows) {
                $io->writeln('No PunchOut accounts yet. Create one with an identity and --for-customer.');

                return Command::SUCCESS;
            }

            $io->table(['ID', 'Protocol', 'Identity', 'Title', 'Shops as', 'State', 'Last used', 'System access'], $rows);

            return Command::SUCCESS;
        }

        try {
            $account = \ConfigboxPunchoutHelper::createAccount(
                (string) $input->getOption('title'),
                (string) $input->getOption('protocol'),
                $identity,
                (int) $input->getOption('for-customer'),
                (string) $input->getOption('secret')
            );
        } catch (\Throwable $e) {
            $io->error('Could not create the account: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->success('PunchOut account "' . $account['identity'] . '" (' . $account['protocol'] . ') created.');


        $io->definitionList(
            ['Entry URL' => 'https://<your shop>/cbx-api/punchout/' . $account['protocol']],
            ['Signs in as' => $account['identity']]
        );

        // Two plain lines last, so a script can take them: the account id, then the secret.
        $io->writeln('<comment>Copy the secret now — it cannot be shown again:</comment>');
        $io->writeln('');
        $output->writeln((string) $account['id']);
        $output->writeln($account['secret']);

        return Command::SUCCESS;
    }
}
