<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:token:mint` — issues a bearer token for the REST API at /cbx-api/v1/.
 *
 * Minting is a CLI command rather than an admin screen on purpose: whoever can run it already has
 * shell access to the site, which is a higher bar than a backend login, and it keeps the secret out
 * of a browser's history, a proxy log and anyone's shoulder.
 *
 * The token is printed ONCE. Only its SHA-256 is stored, so there is no command, screen or query
 * that can show it again — that is the property that makes a leaked database useless.
 *
 * @since  3.7.2
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class TokenMintCommand extends AbstractConfigboxCommand
{

    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:token:mint');
        $this->addArgument(
            'name',
            InputArgument::REQUIRED,
            'What this token is for, e.g. "staging importer". Shown in the listing.'
        );
        $this->addOption(
            'scope',
            's',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'An <area>:<level> scope — catalog:write, orders:read. Repeat for several. Defaults to '
                . 'catalog:read. Write covers read within its area; nothing carries across areas.'
        );
        $this->addOption(
            'preset',
            'p',
            InputOption::VALUE_REQUIRED,
            'A named scope set: author, fulfilment, insights, operator, everything. Expanded at mint '
                . 'time and never stored. Combines with --scope. No preset includes code:write.'
        );
        $this->addOption(
            'expires',
            null,
            InputOption::VALUE_REQUIRED,
            'When it stops working: an ISO date (2027-01-31) or a relative one ("+90 days"). Default: never.'
        );
        $this->addOption(
            'for-customer',
            null,
            InputOption::VALUE_REQUIRED,
            'Bind a STOREFRONT token to a ConfigBox customer id: the token then shops AS that customer, '
                . 'seeing their group\'s prices. Storefront-only, and required for storefront:write. '
                . 'This is a standing impersonation credential - hand it only to that customer\'s own agent.'
        );
        $this->addOption(
            'order-limit',
            null,
            InputOption::VALUE_REQUIRED,
            'For a storefront:order token: what it may order by itself, net per order, in the base '
                . 'currency. A larger order is parked until the customer approves it. Default: no limit.'
        );
        $this->setDescription('Issue a CBX API bearer token');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command issues a bearer token for the CBX REST API.

  <info>bin/magento %command.name% "catalog assistant" --preset=author</info>
  <info>bin/magento %command.name% "fulfilment bot" --scope=orders:write --scope=customers:read</info>
  <info>bin/magento %command.name% "pricing dev" --preset=author --scope=code:write</info>

<comment>THE TOKEN IS SHOWN ONCE.</comment> Only its SHA-256 is kept, so nothing can display it again — not this
command, not the database, not a support engineer. Lost it? Revoke that one and mint another.

Use it as a standard bearer credential (RFC 6750):

  <info>curl -H "Authorization: Bearer cbx_1_xxx" https://example.com/cbx-api/v1/products</info>

<comment>A SCOPE IS AREA:LEVEL.</comment> The area is what the token may touch, the level is how:

  <info>catalog</info>        read, write   products, pages, questions, answers, lists, calculations
  <info>store</info>          write         settings, tax, shipping, payment methods, geography — every token READS it
  <info>customers</info>      read, write   customer records, addresses, reviews, parties
  <info>orders</info>         read, write   orders, quotes, payments (read), order status (write)
  <info>conversations</info>  read, write   the AI advisor's conversations and recommendations
  <info>code</info>           write         PHP the engine evaluates — needs catalog:write beside it
  <info>system</info>         read, write   migrations, charset, system variables

Write covers read within its area. Nothing carries across areas. <info>code:write</info> is permission to
run PHP on the server and is never part of a preset.

<comment>PRESETS</comment> tick the boxes for a common job, and are never stored — the token holds the scopes:

  <info>--preset=author</info>       catalog:write
  <info>--preset=fulfilment</info>   orders:write, customers:read
  <info>--preset=insights</info>     catalog:read, conversations:read
  <info>--preset=operator</info>     store:write, system:write
  <info>--preset=everything</info>   every area but code, at write

<info>configbox:token:scopes</info> prints all of this from the running code. The old <info>read</info> / <info>write</info> / <info>admin</info>
names still expand for one release, with a notice. Give out the narrowest thing that works.

<comment>PREFER AN EXPIRY.</comment> A token with no expiry is one you will still be trusting in three years, long
after you have forgotten which machine holds it. <info>--expires="+90 days"</info> costs nothing to renew.

Related: <info>configbox:token:scopes</info> explains the vocabulary, <info>configbox:token:list</info> shows what exists,
<info>configbox:token:revoke</info> turns one off. The same token works at /cbx-api/v1/... and at POST /cbx-api/mcp.

Exit codes:
  <info>0</info>  issued; the key is the last line of the output
  <info>1</info>  an unknown scope or preset, an expiry that is not a date, a storefront scope without
     --for-customer, or a mistyped option or a missing argument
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

        $name    = (string) $input->getArgument('name');
        $scopes  = (array) $input->getOption('scope');
        $preset  = $input->getOption('preset');
        $expires = $input->getOption('expires');

        try {
            if ($preset !== null && $preset !== '') {
                $scopes = array_merge(\ConfigboxApiTokenHelper::expandPreset((string) $preset), $scopes);
            }

            if (!$scopes) {
                $scopes = [\ConfigboxApiTokenHelper::scope(\ConfigboxApiTokenHelper::AREA_CATALOG, \ConfigboxApiTokenHelper::LEVEL_READ)];
            }

            // Expanded here, before mint() does it again, only so the notices can be shown: a caller
            // typing a deprecated name should be told what it became and that it is going away.
            $notices = [];
            $scopes  = \ConfigboxApiTokenHelper::expandLegacyScopes($scopes, $notices);

            foreach ($notices as $notice) {
                $io->warning($notice);
            }

            $forCustomer = (int) $input->getOption('for-customer');

            $minted = \ConfigboxApiTokenHelper::mint($name, $scopes, $expires, $forCustomer, $input->getOption('order-limit'));
            \ConfigboxApiTokenHelper::recordMaker($minted['id'], \ConfigboxApiTokenHelper::CREATED_VIA_CLI);
        } catch (\Throwable $e) {
            $io->error('Could not mint the token: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->success('Token #' . $minted['id'] . ' minted for "' . $minted['name'] . '".');

        $rows = [['Scopes' => implode(', ', $minted['scopes'])]];
        if (!empty($minted['cb_user_id'])) {
            $rows[] = ['Acts as customer' => '#' . (int) $minted['cb_user_id'] . ' - this token shops as that customer'];
        }
        if ($minted['order_limit_net'] !== null) {
            $rows[] = ['Orders alone up to' => number_format((float) $minted['order_limit_net'], 2, '.', '') . ' net per order'];
        }
        $rows[] = ['Expires' => $minted['expires'] === null ? 'never' : $minted['expires'] . ' UTC'];

        $io->definitionList(...$rows);

        // The secret goes to STDOUT on its own line, unstyled, so `... | tail -1` captures exactly the
        // token and nothing else. Everything above is Symfony style output on the same stream, but a
        // caller scripting this wants one clean line to grab.
        $io->writeln('');
        $io->writeln('<comment>Copy this now — it cannot be shown again:</comment>');
        $io->writeln('');
        $output->writeln($minted['token']);

        return Command::SUCCESS;
    }
}
