<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:product:export` — writes a product and everything belonging to it into a transfer package.
 *
 * The .zip this writes is imported by `configbox:product:import`, by the same commands on the Joomla and
 * WordPress hosts, or by the Product Transfer admin screen. Tax classes, customer groups and product lists
 * are NOT in it: an import matches those by name against the target install, because a package cannot know
 * this store's tax rate.
 *
 * Thin over ConfigboxCliHelper, like every other command here — the decisions and the wording live in the
 * shared core so that three hosts cannot come to disagree about them. This class parses console input,
 * prints, and picks the exit code.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 * @see      \ConfigboxCliHelper::exportProductPackage()
 */
class ProductExportCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:product:export');
        $this->addOption(
            'list',
            'l',
            InputOption::VALUE_NONE,
            'Print every product with its ID and SKU and exit, so you need not guess an argument.'
        );
        $this->addOption(
            'sku',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Export the product with this SKU. Repeat for several. Refused if more than one product has it.'
        );
        $this->addOption(
            'id',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Export the product with this ID. Repeat for several.'
        );
        $this->addOption(
            'out',
            'o',
            InputOption::VALUE_REQUIRED,
            'Where to write the .zip. Defaults to cbx-products-<timestamp>.zip in the current directory.'
        );
        $this->setDescription('Export CBX products as a transfer package');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command writes a product - its pages, questions, answers, calculations,
rules, detail panes and images - into one .zip that another ConfigBox install can import.

See what there is:

  <info>bin/magento %command.name% --list</info>

Export one, by SKU or by ID:

  <info>bin/magento %command.name% --sku=DESK-01 -o /tmp/desk.zip</info>
  <info>bin/magento %command.name% --id=42 --id=43 -o /tmp/two.zip</info>

<comment>AN AMBIGUOUS SKU IS REFUSED, NOT RESOLVED.</comment> SKUs are not unique in this schema, so picking the first
match would write a package that is right today and wrong tomorrow - and you would have no way to tell
which product you got. The command lists the candidates and asks for --id.

WHAT TRAVELS AND WHAT DOES NOT. Everything the product owns travels, including its images and the
calculations its questions point at. References OUT of the product - tax class, customer group, product
lists - do not: they carry meaning (rates, prices) a package cannot know is right on the target, so an
import matches them BY NAME against what is already there and reports any it cannot find.

Exit codes:
  <info>0</info>  the package is written, or the list is printed (--list)
  <info>1</info>  no product named, an unknown or ambiguous SKU, an unknown id, or the package could not be
     written; or a mistyped option or a missing argument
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
        $io->title('CBX — Export Products');

        $this->bootKenedo(false);

        if ($input->getOption('list')) {
            $rows = \ConfigboxCliHelper::listExportableProducts();

            $io->table(
                ['ID', 'SKU', 'Title', 'Status'],
                array_map(
                    static function ($row) {
                        return [$row['id'], $row['sku'], $row['title'], $row['status']];
                    },
                    $rows
                )
            );

            $io->text(count($rows) . ' product(s). Export one with --sku= or --id=.');

            return Command::SUCCESS;
        }

        $skus = (array) $input->getOption('sku');
        $ids  = array_map('intval', (array) $input->getOption('id'));

        if (!$skus && !$ids) {
            $io->error('Nothing to export. Name at least one product with --sku or --id, or use --list to see what there is.');

            return Command::FAILURE;
        }

        $targets = \ConfigboxCliHelper::resolveExportTargets($skus, $ids);

        if ($targets['error'] !== '') {
            foreach ($targets['candidates'] as $candidate) {
                $io->text('  ID ' . $candidate['id'] . '  ' . $candidate['sku'] . '  ' . $candidate['title']);
            }

            $io->error($targets['error']);

            return Command::FAILURE;
        }

        $target = (string) ($input->getOption('out') ?: getcwd() . '/cbx-products-' . gmdate('Ymd-His') . '.zip');

        if ($target[0] !== '/') {
            $target = getcwd() . '/' . $target;
        }

        try {
            $result = \ConfigboxCliHelper::exportProductPackage($targets['ids'], $target);
        } catch (\KenedoValidationException $e) {
            // Something the caller can fix - a target that cannot be written, a product that is not there.
            $io->error($e->getContextualMessage());

            return Command::FAILURE;
        } catch (\Throwable $e) {
            $this->renderLines($io, \ConfigboxCliHelper::describeTransferFailure($e));

            return Command::FAILURE;
        }

        $io->section('Wrote ' . $result['path']);
        $io->text(number_format((int) $result['bytes']) . ' bytes · ' . $result['fileCount'] . ' file(s) carried');

        $io->listing(
            array_map(
                static function ($product) {
                    return ($product['sku'] !== '' ? $product['sku'] . ' — ' : '') . $product['title']
                        . ' (product ' . $product['id'] . ')';
                },
                $result['products']
            )
        );

        $io->success(count($result['products']) . ' product(s) exported.');
        $io->note('Import it with: bin/magento configbox:product:import ' . $result['path']);

        return Command::SUCCESS;
    }
}
