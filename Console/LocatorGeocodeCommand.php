<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:locator:geocode` - the dealer locator's map coordinates of every sales partner.
 *
 * Thin Magento wrapper over ConfigboxPartnerLocator::refreshAllCoordinates(); mirrors the Joomla wrapper
 * (LocatorGeocodeCommand). It asks the lookup service chosen in the settings - OpenStreetMap or Google,
 * outside services - so it is never run by the dev site's seeders: the sample data enters its pins.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class LocatorGeocodeCommand extends AbstractConfigboxCommand
{
    protected function configure(): void
    {
        $this->setName('configbox:locator:geocode');

        $this->addOption(
            'force',
            null,
            InputOption::VALUE_NONE,
            'Look up again also where the address did not change. Coordinates entered by hand are still kept.'
        );

        $this->setDescription('Look up the map coordinates of the sales partners for the dealer locator');

        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command gives every sales partner its pin on the dealer locator's map: it
looks up the coordinates of each partner's address with the service chosen in Settings > Sales
partners > Dealer locator (OpenStreetMap or Google), where they are missing or the address
changed since the last lookup.

Saving a partner does the same for that partner, and the locator page looks up two missing ones
per visit - this command does them all at once, e.g. after an import. OpenStreetMap is asked
once a second, as its usage policy wants. Coordinates entered by hand on the company record are
never replaced. Expired answers are removed from the lookup cache at the end.

  <info>bin/magento %command.name%</info>           look up what is missing or out of date
  <info>bin/magento %command.name% --force</info>   look up every partner again

Exit codes:
  <info>0</info>  done (also when nothing was to do, or an address was not found)
  <info>1</info>  the locator is switched off or no lookup service is chosen, or the run failed
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->bootKenedo(false);

        $io->title('ConfigBox — Dealer Locator Coordinates');

        if (!\ConfigboxPartnerLocator::isSwitchedOn()) {
            $io->error('The dealer locator is switched off (Settings > Sales partners > Dealer locator).');

            return Command::FAILURE;
        }

        if (\ConfigboxPartnerLocator::getGeocoder() === \ConfigboxGeocoder::SERVICE_NONE) {
            $io->error('No lookup service is chosen (Settings > Sales partners > Dealer locator) - enter the coordinates on the company records instead.');

            return Command::FAILURE;
        }

        $io->writeln('Service: ' . \ConfigboxPartnerLocator::getGeocoder());
        $io->newLine();

        $labels = [
            'updated'   => 'found',
            'unchanged' => 'up to date',
            'manual'    => 'entered by hand - kept',
            'not-found' => 'address not found',
            'skipped'   => 'no address',
        ];

        try {
            $counts = \ConfigboxPartnerLocator::refreshAllCoordinates((bool) $input->getOption('force'), function ($row, $outcome) use ($io, $labels) {
                $name = (string) $row->company_name;
                $io->writeln('  ' . $name . str_repeat(' ', max(1, 49 - mb_strlen($name))) . ($labels[$outcome] ?? $outcome));
            });
        } catch (\Throwable $e) {
            $io->error('The lookup failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->newLine();

        foreach ($labels as $outcome => $label) {
            $io->writeln(sprintf('%-24s: %d', ucfirst($label), $counts[$outcome]));
        }

        $io->newLine();
        $io->success('Done.');

        return Command::SUCCESS;
    }
}
