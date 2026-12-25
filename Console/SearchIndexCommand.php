<?php

namespace Rovexo\Cbx\Console;

use Magento\Framework\App\ObjectManager;
use Rovexo\Cbx\Model\Search\SiteSearchAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:search-index` - puts every ConfigBox product's search document into Magento's Catalog Search: the
 * counterpart of Joomla's finder:index and WordPress's wp configbox search-index. See Model\Search\SiteSearchAdapter.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class SearchIndexCommand extends AbstractConfigboxCommand
{
    protected function configure(): void
    {
        $this->setName('configbox:search-index');
        $this->setDescription('Put every ConfigBox product\'s search text into Magento\'s Catalog Search');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command writes the search text of every ConfigBox product (title, SKU,
descriptions, its product lists, questions and answers, a store's own fields) into the Magento products that sell
it, one text per store view in that store's language (attribute cbx_search_text). Magento's Catalog Search then
finds a product by what its configurator offers.

  <info>bin/magento %command.name%</info>

You rarely need it: every change in ConfigBox's catalog updates its products by itself, and Magento's indexer
re-reads only those ("Update by Schedule": at its next run, which cron starts; "Update on Save": at once).
Run it after installing, after changing a store's own search fields or their weights (code, not data), and after
writing ConfigBox's catalog with raw SQL. It does not rebuild Magento's index itself; with "Update by Schedule"
run cron, or <info>bin/magento indexer:reindex catalogsearch_fulltext</info> if you cannot wait.

Exit codes:
  <info>0</info>  the search texts are written
  <info>1</info>  they could not be written (the message says why), or a mistyped option
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('ConfigBox - Search index');

        $this->bootKenedo();

        try {
            $count = ObjectManager::getInstance()->get(SiteSearchAdapter::class)->updateAll();
        } catch (\Throwable $e) {
            $io->error('Could not write the search texts: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $io->success(sprintf('Search texts written for %d ConfigBox products. Magento\'s indexer re-reads them at its next run.', $count));
        return Command::SUCCESS;
    }
}
