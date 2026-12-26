<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:product:import` — puts a product transfer package back.
 *
 * HOW THIS HANDLES THE THINGS THE SCREEN ASKS AN OPERATOR ABOUT. The admin screen shows the check's
 * findings and collects a tick per kind of warning before it will import. There is nobody to tick a box
 * here, so:
 *
 *   BLOCKERS  always refuse, on any run. Nothing makes them safe.
 *   WARNINGS  refuse UNLESS accepted deliberately - interactively by answering the prompt, or
 *             non-interactively with --force. A deploy step that has not said --force gets a clear
 *             refusal rather than a silent overwrite.
 *   NOTICES   printed, and proceeded past.
 *
 * That asymmetry is the point: an import can delete a product's records and take live cart rows with them,
 * so "no answer" must mean no. The rule itself lives in ConfigboxCliHelper::mayImportPackage() so that all
 * three hosts and the MCP surface enforce one rule rather than four similar ones.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 * @see      \ConfigboxCliHelper::mayImportPackage()
 */
class ProductImportCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:product:import');
        $this->addArgument(
            'package',
            InputArgument::REQUIRED,
            'The .zip written by configbox:product:export or by the Product Transfer screen.'
        );
        $this->addOption(
            'mode',
            null,
            InputOption::VALUE_REQUIRED,
            'How records get their IDs: "new" adds the products alongside what is here; "exact" replaces '
            . 'the matching products, keeping the package\'s IDs and removing records the package lacks.',
            'new'
        );
        $this->addOption(
            'new-ids',
            null,
            InputOption::VALUE_NONE,
            'In --mode=exact: where an ID the package wants belongs to a DIFFERENT product here, import '
            . 'that item under a new ID instead of overwriting it. Without this such a clash is a blocker.'
        );
        $this->addOption(
            'force',
            'f',
            InputOption::VALUE_NONE,
            'Accept the warnings and proceed. Required for a non-interactive run that raises any.'
        );
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Run the same check the import runs, report it, and import nothing.'
        );
        $this->setDescription('Import a CBX product transfer package');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command imports a product package written by <info>configbox:product:export</info> or by the
Product Transfer screen.

ALWAYS LOOK FIRST. The check is read-only and tells you exactly what the import would do:

  <info>bin/magento %command.name% package.zip --dry-run</info>

Add the products alongside what this install already has — every record gets a new ID:

  <info>bin/magento %command.name% package.zip</info>

Push staging to live — replace the matching products, keeping their IDs, and remove records this site has
that the package does not:

  <info>bin/magento %command.name% package.zip --mode=exact</info>

<comment>THE TWO MODES ARE NOT INTERCHANGEABLE.</comment> "new" only ever adds. "exact" overwrites and DELETES, and deleting a
question takes any saved cart configuration referring to it with it. Use "exact" when the two installs are
meant to end up identical, "new" otherwise.

WARNINGS AND CONFIRMATION. The check grades what it finds:

  <comment>blocker</comment>  the import cannot proceed, and no flag overrides it.
  <comment>warning</comment>  your decision — a CBX version that differs, a tax class this site does not have, cart rows
           that will be deleted. Interactively you are asked; non-interactively you must pass --force.
  <comment>notice</comment>   worth knowing, needs no decision.

So a scripted run that raises warnings and has not said --force <comment>refuses</comment> rather than guessing:

  <info>bin/magento %command.name% package.zip --mode=exact --force</info>

CLASHING IDS. In "exact" mode the package keeps its record IDs — and two installs allocate IDs from the
same sequence, so an ID the package wants can already belong to a completely unrelated product here.
Overwriting it would silently change THAT product, so it is a blocker. To import anyway, giving just the
clashing items new IDs and leaving the other products alone:

  <info>bin/magento %command.name% package.zip --mode=exact --new-ids --force</info>

Everything inside the imported product that refers to a renumbered item is updated to match.

REFERENCES OUT OF THE PACKAGE — tax classes, customer groups, product lists — are matched BY NAME against
what this install already has. One that cannot be found is reported and the field is left empty; it is
never invented, because a package cannot know this store's tax rate.

LANGUAGES. The package carries the texts in the source shop's languages. A language this store has under
another tag is mapped to it: en-US texts land in en-GB (and back), likewise fr-CA/fr-FR, pt-BR/pt-PT. Where
the package also carries this store's own tag, that one wins. The check names each mapping (notice) and
each language this store has no active language for (warning: those texts are not imported).

WHEN IT FAILS you are told four things, because a CLI has nobody to ask a follow-up: what went wrong, WHERE
in the package (down to the record), what state this install is in now, and where the logs are. Products
import one transaction each, so a package that fails on its third product has left two behind — and it says
so.

Exit codes:
  <info>0</info>  imported, a --dry-run without blockers, or you answered no at the prompt
  <info>1</info>  no such file, an unknown --mode, a blocker, warnings in a non-interactive run without --force,
     or the import failed; or a mistyped option or a missing argument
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
        $io->title('CBX — Import Products');

        $this->bootKenedo(false);

        $package = (string) $input->getArgument('package');
        $mode    = (string) $input->getOption('mode');
        $newIds  = (bool) $input->getOption('new-ids');
        $force   = (bool) $input->getOption('force');
        $dryRun  = (bool) $input->getOption('dry-run');

        if ($package !== '' && $package[0] !== '/') {
            $package = getcwd() . '/' . $package;
        }

        // EXISTENCE ONLY. A directory, an unreadable file, an empty one and a damaged zip each get their
        // own sentence from the package reader; an is_file() check here is false for all of them and would
        // answer every one with "No package at X", hiding the better message behind a worse one.
        if (!file_exists($package)) {
            $io->error('No package at "' . $package . '".');

            return Command::FAILURE;
        }

        if (!\ConfigboxCliHelper::isTransferMode($mode)) {
            $io->error('--mode must be "new" or "exact", got "' . $mode . '".');

            return Command::FAILURE;
        }

        if ($newIds && $mode !== 'exact') {
            $io->warning('--new-ids only means anything in --mode=exact, where the package keeps its IDs. Ignoring it.');
            $newIds = false;
        }

        try {
            $validation = \ConfigboxCliHelper::checkProductPackage($package, $mode, $newIds);
        } catch (\KenedoValidationException $e) {
            $io->error($e->getContextualMessage());

            return Command::FAILURE;
        } catch (\Throwable $e) {
            $io->error('The package could not be read: '
                . ($e instanceof \KenedoException ? $e->getContextualMessage() : $e->getMessage()));
            $io->note(\ConfigboxProductTransferHelper::getLogHint());

            return Command::FAILURE;
        }

        $io->section(basename($package) . '  ·  mode: ' . $mode . ($newIds ? '  ·  clashing IDs get new ones' : ''));

        $this->renderLines($io, \ConfigboxCliHelper::describePackageCheck($validation, $mode, $newIds));

        if ($dryRun) {
            $io->note('--dry-run: nothing was imported.'
                . ($validation['warningKinds']
                    ? ' A real run would need ' . ($input->isInteractive() ? 'your confirmation' : '--force') . '.'
                    : ''));

            return Command::SUCCESS;
        }

        // Interactively the operator IS the acceptance, so ask; otherwise --force is the scripted
        // equivalent of ticking the boxes on the screen.
        $accepted = $force;

        if ($validation['canProceed'] && $validation['warningKinds'] && !$force && $input->isInteractive()) {
            $accepted = $io->confirm('Proceed despite the ' . count($validation['warningKinds']) . ' warning(s) above?', false);
        }

        $verdict = \ConfigboxCliHelper::mayImportPackage($validation, $accepted, $input->isInteractive() && !$force);

        if (!$verdict['allowed']) {
            // An operator who answered "no" aborted; anything else is a refusal, and a deploy branches on
            // the exit code rather than on the prose.
            if ($validation['canProceed'] && $input->isInteractive() && !$force) {
                $io->note($verdict['reason']);

                return Command::SUCCESS;
            }

            $io->error($verdict['reason']);

            return Command::FAILURE;
        }

        $imported = [];

        try {
            \ConfigboxCliHelper::importProductPackage($package, $validation, $mode, $imported);
        } catch (\Throwable $e) {
            $this->renderLines(
                $io,
                \ConfigboxCliHelper::describeTransferFailure($e, $imported, count($validation['products']))
            );

            return Command::FAILURE;
        }

        foreach ($imported as $entry) {
            $io->text('  imported ' . $entry['label'] . ' as product ' . $entry['productId']
                . ($entry['removedCount'] ? ' (' . $entry['removedCount'] . ' record(s) removed)' : ''));

            // No tax class came with it: the store's default one, or that there is none
            // (ConfigboxProductTransferImportHelper::applyDefaultTaxClass())
            if ($entry['taxNote'] !== '') {
                $io->text('    ' . $entry['taxNote']);
            }
        }

        $io->success(count($imported) . ' product(s) imported.');

        return Command::SUCCESS;
    }
}
