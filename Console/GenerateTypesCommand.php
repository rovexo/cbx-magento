<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:generate-types` — regenerates record classes and JSON schemas from the models.
 *
 * Thin bin/magento wrapper over ConfigboxCliHelper::generateTypes(), which delegates to
 * ConfigboxTypeGenerator in the component. The generator is platform-agnostic and lives in the
 * component so that the WordPress and Magento builds can drive it too; only this wrapper is
 * Magento-specific.
 *
 * @since  3.4.4
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class GenerateTypesCommand extends AbstractConfigboxCommand
{

    /**
     * Configures the command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setName('configbox:generate-types');
        $this->addOption(
            'check',
            null,
            InputOption::VALUE_NONE,
            'Verify the committed artifacts match the definitions and exit non-zero if not. Writes nothing.'
        );
        $this->addOption(
            'schema-drift',
            null,
            InputOption::VALUE_NONE,
            'Report properties whose declared dataType/nullable disagrees with the live table, then exit.'
        );
        $this->addOption(
            'ignore-customization',
            null,
            InputOption::VALUE_NONE,
            'Build from stock definitions only — no model_property_customization merge, no customization models. '
            . 'What the release packagers use.'
        );
        $this->addOption(
            'output-dir',
            null,
            InputOption::VALUE_REQUIRED,
            'Write the artifacts to this directory instead of the component\'s generated/ '
            . '(for packaging; not combinable with --check).'
        );
        $this->setDescription('Regenerate CBX record classes and JSON schemas');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command regenerates one typed record class and one JSON schema per entity
from the models' property definitions. Both artifacts are produced in a single pass, so they cannot
describe different shapes.

  <info>bin/magento %command.name%</info>

Which models take part is decided by <comment>KenedoModel::getEntityName()</comment>: a model that returns a name
is generated under that name, and one that returns '' is skipped. Output is deterministic — fields
are emitted alphabetically and nothing carries a timestamp — so re-running with no definition change
produces no diff.

<comment>ONE ARTIFACT SET, COMMITTED, CUSTOMIZATION BAKED IN.</comment> The command writes to
<comment>the component's generated/</comment> from the EFFECTIVE definitions: <comment>model_property_customization</comment>
merged in, and customization models under <comment>data/customization/models/</comment> included (they opt in like any
model, via getEntityName()). Generated artifacts are shipped code: changing what they say is a
codebase change. If your customization changes shapes, re-run this command and commit the updated
artifacts with it — <info>--check</info> fails until you do. Entities and fields a customization adds are
marked with <comment>x-configbox-origin</comment>. Nothing is ever generated into the writable <comment>data/</comment> tree.

<comment>STOCK BUILDS — WHAT A RELEASE SHIPS.</comment> A dev checkout usually has a customization layer installed, and
an official release must not carry that install's amendments in its artifacts. <info>--ignore-customization</info>
builds from the stock definitions only: no customization merge, no customization models. The release
packagers run exactly this, with <info>--output-dir</info> pointing into their staging area, so the package ships
a stock set while the checkout's committed set stays untouched:

  <info>bin/magento %command.name% --ignore-customization --output-dir /tmp/stock-generated</info>

With <info>--check</info>, <info>--ignore-customization</info> asks a different question: are the COMMITTED artifacts exactly
the stock build — i.e. free of this install's customization? (On a customized install whose committed
set follows the doctrine above, that check is EXPECTED to fail; it exists as a release gate.)
A customization that shadows stock classes (a model of the same basename, a property type file under
<comment>data/customization/properties/</comment>) still takes part even in a stock build — the loaded class IS the
definition — so the command lists such classes as a warning instead of pretending they were not there.

<comment>CI DRIFT GATE.</comment> Use <info>--check</info> to verify the committed artifacts still match the definitions. It
writes nothing and exits non-zero when a file is missing, stale, or orphaned, so a pipeline can fail
a build whose generated code was not regenerated:

  <info>bin/magento %command.name% --check</info>

<comment>FINDING TYPE OVERRIDES.</comment> Property classes carry default column types; a definition only needs an
explicit <comment>'dataType'</comment> or <comment>'nullable'</comment> where the default is wrong. <info>--schema-drift</info> compares every
column-backed property against the live table and names the ones that disagree, which is the list of
definitions worth annotating. It is a diagnostic — the database is never the source of truth and
nothing is rewritten:

  <info>bin/magento %command.name% --schema-drift</info>

Generated files are never hand-edited; the next run overwrites them and deletes anything that is no
longer generated. Both output directories must be writable by the CLI user.

Exit codes:
  <info>0</info>  generated; with --check everything is current; --schema-drift always (it only reports)
  <info>1</info>  --check found a missing, stale or orphaned file, a directory was not writable, --output-dir was
     combined with --check, or a mistyped option or a missing argument
  <info>2</info>  AI agents, procurement and API is not part of the CBX licence (one stderr line addon_required: ai)
HELP
        );
    }

    /**
     * Executes the command.
     *
     * @param   InputInterface   $input   The console input.
     * @param   OutputInterface  $output  The console output.
     *
     * @return  integer  The command exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $mode                = \ConfigboxTypeGenerator::MODE_BASE;
        $ignoreCustomization = (bool) $input->getOption('ignore-customization');
        $outputDir           = (string) ($input->getOption('output-dir') ?? '');
        $flavour             = $ignoreCustomization ? ', stock only' : '';

        if ($outputDir !== '' && $input->getOption('check')) {
            // --check answers for the committed set; silently checking a different directory would
            // make its exit code mean something else than every pipeline expects.
            $io->error('--output-dir applies to generation only. --check always verifies the committed set.');

            return Command::FAILURE;
        }

        if ($input->getOption('schema-drift')) {
            $io->title('CBX — Property/Schema Drift' . ($ignoreCustomization ? ' (stock only)' : ''));

            try {
                $mismatches = \ConfigboxCliHelper::reportTypeSchemaDrift($ignoreCustomization);
            } catch (\Throwable $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }

            $this->renderLines($io, \ConfigboxCliHelper::describeSchemaDrift($mismatches));

            // Advisory only — a mismatch is a to-do, not a broken build.
            return Command::SUCCESS;
        }

        if ($input->getOption('check')) {
            $io->title('CBX — Generated Type Check (' . $mode . $flavour . ')');

            try {
                $drift = \ConfigboxCliHelper::checkTypes($mode, $ignoreCustomization);
            } catch (\Throwable $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }

            $this->renderLines($io, \ConfigboxCliHelper::describeTypeDrift($drift));

            return $drift ? Command::FAILURE : Command::SUCCESS;
        }

        $io->title('CBX — Generate Types (' . $mode . $flavour . ')');

        try {
            $result = \ConfigboxCliHelper::generateTypes($mode, $ignoreCustomization, $outputDir !== '' ? $outputDir : null);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $this->renderLines($io, \ConfigboxCliHelper::describeTypeGenerationResult($result));

        return Command::SUCCESS;
    }
}
