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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `cbx:key:create` - makes a key for the API, for an AI or for a command.
 *
 * @since  4.2.0
 */
class KeyCreateCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('cbx:key:create');
        $this->addArgument('name', InputArgument::REQUIRED, 'What the key is for, e.g. "ERP". Shown in the list.');
        $this->addOption('permission', 'p', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'What it may do: catalog:view, orders:manage. Repeat for several.');
        $this->addOption('preset', null, InputOption::VALUE_REQUIRED, 'A ready-made list of permissions; cbx:key:permissions names them. Combines with --permission.');
        $this->addOption('owner', null, InputOption::VALUE_REQUIRED, 'A personal key: the user name of the member of staff it works for.');
        $this->addOption('everything', null, InputOption::VALUE_NONE, 'With --owner: everything the owner may do, now and later. PHP code only with --permission=code:manage.');
        $this->addOption('server', null, InputOption::VALUE_NONE, 'A key for the command line of this server. The API refuses it.');
        $this->addOption('for-customer', null, InputOption::VALUE_REQUIRED, 'A key of a customer: the number of the customer it acts as.');
        $this->addOption('contact', null, InputOption::VALUE_REQUIRED, 'For a key of the store: the user name of the person to ask about it.');
        $this->addOption('expires', null, InputOption::VALUE_REQUIRED, 'When it stops working: 2027-01-31 or "+90 days". A personal key lives a year at most.');
        $this->addOption('order-limit', null, InputOption::VALUE_REQUIRED, 'With shop:order: what it may order by itself, net per order. A larger order waits for the customer.');
        $this->setDescription('Make a key for the API, an AI or a command (shown once)');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command makes a key. There are four kinds:

  <info>bin/magento %command.name% "ERP" --preset=erp --contact=anna</info>              for the store
  <info>bin/magento %command.name% "My scripts" --owner=anna --everything</info>         for a member of staff
  <info>bin/magento %command.name% "Payments job" --server -p payments:manage</info>     for a command on this server
  <info>bin/magento %command.name% "Buyer" --for-customer=42 -p shop:manage</info>       for a customer

<comment>THE KEY IS SHOWN ONCE,</comment> on the last line of the output. CBX keeps only a fingerprint of it. Lost it? Revoke
that one and make another.

Send it with a request:  <info>curl -H "Authorization: Bearer cbx_1_xxx" https://example.com/cbx-api/v1/products</info>
Give it to a command:    <info>CBX_KEY=cbx_1_xxx bin/magento configbox:payments:poll</info>

A key never does more than the key this command runs with. Deciding on requests, pricing quotes, personal data and
PHP code are in no preset: name them one by one.

Related: <info>cbx:key:permissions</info> lists the permissions and presets, <info>cbx:key:list</info> the keys, <info>cbx:key:revoke</info> ends one.

Exit codes:
  <info>0</info>  made; the key is the last line of the output
  <info>1</info>  an unknown permission, preset, account or customer, a date that cannot be read, or a mistyped option
  <info>2</info>  AI agents, procurement and API is not part of the CBX licence (one stderr line addon_required: ai)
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

        // The key of the command line is part of every licence, the others belong to the API
        if (!$input->getOption('server') && !\ConfigboxLicense::has(\ConfigboxLicense::ADDON_AI)) {
            fwrite(STDERR, \ConfigboxCliHelper::describeAddonRequired(\ConfigboxLicense::ADDON_AI) . PHP_EOL);

            return \ConfigboxCliHelper::EXIT_ADDON_REQUIRED;
        }

        $limit = $input->getOption('order-limit');

        try {
            $key = Cbx::get(KeyCommands::class)->create(
                (string) $input->getArgument('name'),
                array_map('strval', (array) $input->getOption('permission')),
                (string) $input->getOption('preset'),
                (string) $input->getOption('owner'),
                (bool) $input->getOption('everything'),
                (int) $input->getOption('for-customer'),
                (bool) $input->getOption('server'),
                (string) $input->getOption('contact'),
                $input->getOption('expires'),
                ($limit !== null && $limit !== '') ? (float) str_replace(',', '.', (string) $limit) : null
            );
        } catch (\Throwable $e) {
            $io->error('Could not make the key: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->success('Key #' . $key['id'] . ' made for "' . $key['name'] . '".');
        $io->definitionList(
            ['Permissions' => $input->getOption('everything') ? trim('everything the owner may do, ' . implode(', ', $key['scopes']), ', ') : implode(', ', $key['scopes'])],
            ['Expires' => $key['expires'] === null ? 'never' : $key['expires'] . ' UTC']
        );
        $io->writeln('<comment>Copy this now - it cannot be shown again:</comment>');
        $io->writeln('');

        // On a line of its own and the last one, so that `| tail -1` is the key and nothing else
        $output->writeln($key['token']);

        return Command::SUCCESS;
    }
}
