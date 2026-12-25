<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:token:scopes` — prints the scope vocabulary, from the code that enforces it.
 *
 * The areas, the twelve grantable scopes, the presets and the rules are all read from
 * ConfigboxApiTokenHelper at run time, so this listing cannot drift from what a token may actually
 * hold. It exists because "which scopes are there, and what does each one mean" is the question
 * asked immediately before minting, and the answer should not require opening a document.
 *
 * `--json` emits the same vocabulary as one JSON object, for a script that builds a mint command or
 * an admin tool that wants to render the grid itself.
 *
 * @since  3.8.17
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class TokenScopesCommand extends AbstractConfigboxCommand
{

    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:token:scopes');
        $this->addOption(
            'json',
            null,
            InputOption::VALUE_NONE,
            'Emit the vocabulary as one JSON object (areas, scopes, floor, presets, legacy aliases) instead of tables.'
        );
        $this->setDescription('Show the API token scopes: the areas, the presets and the rules');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command prints the scope vocabulary a CBX API token can hold — read from
the same code that enforces it, so it is always the current list.

  <info>bin/magento %command.name%</info>
  <info>bin/magento %command.name% --json</info>

A scope is <info>area:level</info>. The AREA is what a token may touch — catalog, store, customers, orders,
conversations, code, system. The LEVEL is how — read or write. The rules:

  1. Within an area, write covers read. <info>catalog:write</info> can read the catalog.
  2. Across areas, nothing carries. Seven independent switches.
  3. <info>store:read</info> is the floor: every token has it and it cannot be granted or revoked.
  4. <info>code:write</info> is never enough alone — a code calculation needs catalog:write AND code:write.
     No preset includes it.

A PRESET is a name that <info>configbox:token:mint --preset</info> expands to a scope list and then forgets;
the token stores the scopes, never the preset name.

Related: <info>configbox:token:mint</info> issues a token, <info>configbox:token:list</info> shows what exists,
<info>configbox:token:revoke</info> turns one off. The full reference is
docs/technical/com_configbox_api_tokens_and_scopes.md.

Exit codes:
  <info>0</info>  printed
  <info>1</info>  A mistyped option or a missing argument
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

        $areas   = \ConfigboxApiTokenHelper::getAreas();
        $scopes  = \ConfigboxApiTokenHelper::getKnownScopes();
        $floor   = \ConfigboxApiTokenHelper::getFloorScopes();
        $presets = \ConfigboxApiTokenHelper::getPresets();

        if ($input->getOption('json')) {
            $legacy  = [];
            $notices = [];

            foreach ([\ConfigboxApiTokenHelper::LEGACY_READ, \ConfigboxApiTokenHelper::LEGACY_WRITE, \ConfigboxApiTokenHelper::LEGACY_ADMIN] as $name) {
                $legacy[$name] = \ConfigboxApiTokenHelper::expandLegacyScopes([$name], $notices);
            }

            $document = [
                'areas'   => $areas,
                'scopes'  => $scopes,
                'floor'   => $floor,
                'presets' => $presets,
                'legacy'  => $legacy,
                'rules'   => [
                    'Within an area, write implies read.',
                    'Across areas, nothing implies anything.',
                    'store:read is the floor - every token has it; it cannot be granted or revoked.',
                    'code:write is only ever a conjunction with catalog:write, and no preset includes it.',
                ],
            ];

            $output->writeln(json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        $io->title('CBX API token scopes');

        $io->section('The areas - what a token may touch');

        $rows = [];

        foreach ($areas as $area => $info) {
            $read  = in_array(\ConfigboxApiTokenHelper::LEVEL_READ, $info['levels'], true)
                ? \ConfigboxApiTokenHelper::scope($area, \ConfigboxApiTokenHelper::LEVEL_READ)
                : (in_array(\ConfigboxApiTokenHelper::scope($area, \ConfigboxApiTokenHelper::LEVEL_READ), $floor, true) ? '(every token)' : '(via catalog:read)');
            $write = in_array(\ConfigboxApiTokenHelper::LEVEL_WRITE, $info['levels'], true)
                ? \ConfigboxApiTokenHelper::scope($area, \ConfigboxApiTokenHelper::LEVEL_WRITE)
                : '-';

            $rows[] = [$area, $read, $write, wordwrap($info['holds'], 60, "\n", true)];
        }

        $io->table(['Area', 'Read', 'Write', 'Holds'], $rows);

        $io->text([
            count($scopes) . ' grantable scopes: <info>' . implode('</info>, <info>', $scopes) . '</info>',
            '',
            'Write covers read within its area. Nothing carries across areas. Every token reads the',
            'store area; the floor cannot be granted or revoked. <info>code:write</info> is permission to run PHP',
            'on this server: it needs catalog:write beside it, and no preset includes it.',
        ]);

        $io->section('The presets - configbox:token:mint --preset=<name>');

        $rows = [];

        foreach ($presets as $name => $preset) {
            $rows[] = [$name, implode(', ', $preset['scopes']), wordwrap($preset['description'], 56, "\n", true)];
        }

        $io->table(['Preset', 'Expands to', 'For'], $rows);

        $io->section('Where to mint');

        $io->text([
            'Admin:  ConfigBox > API Tokens > Add - tick the grid, or start from a preset button.',
            'CLI:    <info>bin/magento configbox:token:mint "<name>" --preset=author</info>',
            '        <info>bin/magento configbox:token:mint "<name>" --scope=orders:write --scope=customers:read</info>',
            '',
            'The token is shown once. Send it as <info>Authorization: Bearer <token></info> to /cbx-api/v1/... and',
            'to POST /cbx-api/mcp alike - one credential, one meaning, both surfaces.',
        ]);

        return Command::SUCCESS;
    }
}
