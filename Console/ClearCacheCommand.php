<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:cache:clear` — clears all ConfigBox caches.
 *
 * Thin Magento wrapper over ConfigboxCliHelper::clearCache(). See that method for what is cleared
 * (calculation/translation/assignment/pricing/product-data caches; the file cache dir or the APCu
 * namespace; OPcache is invalidated for the cached files). Regeneration is lazy.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ClearCacheCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:cache:clear');
        $this->setDescription('Clear all ConfigBox caches');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command clears every ConfigBox cache (calculations, translations,
answer/pricing/product data and the assignment maps). Caches rebuild lazily on next access, so there is
nothing to warm afterwards.

  <info>bin/magento %command.name%</info>

This clears ConfigBox's own caches only, leaving Magento's untouched. The reverse is automatic:
<info>bin/magento cache:flush</info> and <info>cache:clean</info> (and the admin's Cache Management buttons) also clear
the ConfigBox caches.

Note on APCu: ConfigBox namespaces its APCu entries with a cache generation stored on disk. A CLI
clear bumps that generation, so the web server's APCu entries are invalidated too and rebuild
lazily — no PHP-FPM reload needed. The command warns if the generation file is not writable.

Exit codes:
  <info>0</info>  the caches are cleared
  <info>1</info>  the cache could not be cleared, or a mistyped option or a missing argument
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
        $io->title('ConfigBox — Clear Cache');

        $this->bootKenedo();

        try {
            $result = \ConfigboxCliHelper::clearCache();
        } catch (\Throwable $e) {
            $io->error('Could not clear the ConfigBox cache: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $this->renderLines($io, \ConfigboxCliHelper::describeCacheResult($result));

        return !empty($result['cleared']) ? Command::SUCCESS : Command::FAILURE;
    }
}
