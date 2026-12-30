<?php

namespace Rovexo\Cbx\Console;

use Rovexo\Cbx\Model\AccountOrders\MemberAccounts;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * bin/magento configbox:company-members:link [--apply]: the members of ConfigBox buying companies that ConfigBox
 * knows no Magento customer of, and the customer each would be tied to (Model\AccountOrders\MemberAccounts).
 */
class LinkCompanyMembersCommand extends Command
{
    /** @var MemberAccounts */
    protected $members;

    public function __construct(MemberAccounts $members)
    {
        $this->members = $members;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('configbox:company-members:link');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Tie the members to their customer. Without it, nothing is changed.');
        $this->setDescription('Tie members of ConfigBox company accounts to their Magento customer by e-mail address');
        $this->setHelp(
            <<<'HELP'
The customer area lists the Magento orders of a company account's members by their Magento customer. A member that
ConfigBox knows no customer of is tied to one by <info>%command.name% --apply</info>, only where it is certain:
the member's e-mail address is that of exactly one confirmed customer, and no other ConfigBox person names that
customer. The rest is listed with the reason, for you to decide.

  <info>bin/magento %command.name%</info>          lists what would be done, changes nothing
  <info>bin/magento %command.name% --apply</info>  ties them

Exit codes:
  <info>0</info>  done, or nothing to do (without --apply: every member listed can be tied)
  <info>1</info>  members are left that cannot be tied (each is listed with the reason), or a mistyped option
HELP
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply');
        $report = $this->members->link($apply);

        if (!$report) {
            $io->success('Every member of a company account has a Magento customer.');
            return Command::SUCCESS;
        }

        $io->table(
            ['Person', 'Name', 'E-mail', 'Company', 'Customer', $apply ? 'Done' : 'Would be'],
            array_map(static fn (array $row): array => [$row['party'], $row['name'], $row['email'], $row['company'], $row['customer'] ?: '', $row['outcome']], $report)
        );

        $linked = \count(array_filter($report, static fn (array $row): bool => $row['outcome'] === MemberAccounts::LINKED));
        $left = \count($report) - $linked;
        $io->text(($apply ? 'Tied: ' : 'Would be tied: ') . $linked . '. Left as they are: ' . $left . '.');
        if (!$apply && $linked > 0) {
            $io->note('Nothing was changed. Run it again with --apply to tie them.');
        }

        return $left > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
