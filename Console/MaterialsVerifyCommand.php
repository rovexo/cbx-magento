<?php

/**
 * configbox:materials:verify — run the reference configurations of the materials lists.
 */

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The materials lists' regression check, for cron and for CI: every reference configuration runs
 * again, and the exit code says whether they all still give what they are supposed to.
 */
// Ported one for one from cbx-joomla's wrapper of the same name (2026-12-12, CLI parity).
class MaterialsVerifyCommand extends AbstractConfigboxCommand
{

    protected function configure(): void
    {
        $this->setName('configbox:materials:verify');
        $this->addOption(
            'product',
            null,
            InputOption::VALUE_REQUIRED,
            'Only this product (by id). Default: every product that has reference configurations.'
        );

        $this->addOption(
            'stale-fails',
            null,
            InputOption::VALUE_NONE,
            'Count a stale reference (one naming an answer that no longer exists) as a failure.'
        );

        $this->setDescription('Run the reference configurations of the materials lists and report which still pass');

        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command runs every reference configuration - a saved set of
selections with the materials it is supposed to give - against the current materials lists and
reports, per reference, whether the result still matches.

A reference that differs names what changed: a part that is new, a part that is gone, a quantity
that moved, a group promise that is broken. A stale reference names an answer that no longer
exists and is reported but does not fail the run unless --stale-fails is given.

The exit code is non-zero when any reference fails, so a deploy script or a CI job can stop on a
materials list that changed what an order would get.

  <info>php %command.full_name%</info>                  every product
  <info>php %command.full_name% --product=12</info>     one product

Exit codes:
  <info>0</info>  every reference configuration passes (stale ones are only reported), or there is none
  <info>1</info>  a reference gives different materials - or is stale, with --stale-fails; --product is not an
     id; or a mistyped option or a missing argument
  <info>2</info>  Bill of materials is not part of the CBX licence (one stderr line addon_required: bom)
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $io->title('ConfigBox — Materials Lists: Reference Configurations');

        $product = $input->getOption('product');

        if ($product !== null && !ctype_digit((string) $product)) {
            $io->error('--product takes a product id.');

            return Command::FAILURE;
        }

        $report = \ConfigboxCliHelper::verifyMaterials($product === null ? null : (int) $product);

        if (!$report['references']) {
            $io->warning('No reference configuration to run. Save one from the materials preview in the admin.');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($report['references'] as $reference) {
            $rows[] = [
                $reference['productTitle'],
                $reference['title'],
                strtoupper($reference['result']),
                implode("\n", $reference['summary']),
            ];
        }

        $io->table(['Product', 'Reference', 'Result', 'What changed'], $rows);

        $io->writeln('Passed : ' . $report['passed']);
        $io->writeln('Failed : ' . $report['failed']);
        $io->writeln('Stale  : ' . $report['stale']);
        $io->newLine();

        $failed = $report['failed'] + ((bool) $input->getOption('stale-fails') ? $report['stale'] : 0);

        if ($failed) {
            $io->error($failed . ' reference configuration(s) do not give what they are supposed to.');

            return Command::FAILURE;
        }

        $io->success('Every reference configuration still passes.');

        return Command::SUCCESS;
    }
}
