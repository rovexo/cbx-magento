<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A command under the name it had before (configbox:token:*): it says the name of today and does nothing else
 * (ConfigboxCliHelper::RETIRED_COMMANDS). One instance per old name, named in etc/di.xml.
 *
 * @since  4.2.0
 */
class RetiredCommand extends AbstractConfigboxCommand
{
    /**
     * @param string $name The old name, with colons
     */
    public function __construct(string $name)
    {
        parent::__construct($name);
    }

    /**
     * The options and arguments of before are not looked at: whatever came with the old name, the answer is the new one.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Has another name now');
        $this->setHidden(true);
        $this->ignoreValidationErrors();
    }

    /**
     * @param InputInterface  $input  The console input.
     * @param OutputInterface $output The console output.
     *
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->bootKenedo(false);
        fwrite(STDERR, \ConfigboxCliHelper::getRetiredCommandText((string) $this->getName()) . PHP_EOL);

        return Command::FAILURE;
    }
}
