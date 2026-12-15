<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:secrets:rotate` — re-encrypts the stored credentials after Magento's encryption key changed.
 *
 * Thin Magento wrapper over ConfigboxSecretRotation::rotate(); mirrors the Joomla command. The old key is
 * read from the environment variable CBX_OLD_SITE_SECRET, a hidden prompt or standard input - never from an
 * argument, which would leave it in the shell history and the process list.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class SecretsRotateCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:secrets:rotate');
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Check that every stored credential opens with the old secret and count them; change nothing.'
        );
        $this->setDescription('Re-encrypt the stored payment and part-source credentials after the encryption key changed');
        $this->setHelp(
            <<<'HELP'
ConfigBox encrypts the credentials it stores (payment method keys, part-source passwords, ...) with a
key derived from Magento's encryption key - <comment>crypt/key</comment> in app/etc/env.php. When that
changes (Magento's own <comment>encryption:key:change</comment> adds a key to it), every credential has to
be encrypted again, or it reads as empty.

  1. Note the current value of <comment>crypt/key</comment>, then change the key.
  2. Run this command and give it the OLD value, exactly as it was (all its lines, if it had several):

  <info>CBX_OLD_SITE_SECRET='old value' bin/magento %command.name% --dry-run</info>
  <info>CBX_OLD_SITE_SECRET='old value' bin/magento %command.name%</info>

  or type it when asked (it is not shown; one line only), or pipe it in:

  <info>bin/magento %command.name% < old-secret.txt</info>

Every value is checked first; when one opens with neither the old nor the current secret nothing is
written. Values already on the current secret are left alone, so a second run is harmless.

What cannot be carried over: sign-in backup codes are kept as hashes made with the secret - they stop
working and people make new ones. Passkeys keep working.

Exit codes:
  <info>0</info>  re-encrypted (with --dry-run: everything can be)
  <info>1</info>  no old secret given, the old secret is the current one, or a value opens with neither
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
        $dryRun = (bool) $input->getOption('dry-run');

        $this->bootKenedo(false);

        $io->title('ConfigBox — Re-encrypt stored credentials' . ($dryRun ? ' (dry run)' : ''));

        $oldSecret = (string) getenv('CBX_OLD_SITE_SECRET');

        if ($oldSecret === '') {
            if ($input->isInteractive() && function_exists('posix_isatty') && @posix_isatty(STDIN)) {
                $oldSecret = (string) $io->askHidden('The encryption key BEFORE the change');
            } else {
                $oldSecret = trim((string) stream_get_contents(STDIN));
            }
        }

        if ($oldSecret === '') {
            $io->error('No old secret given. Set CBX_OLD_SITE_SECRET or pass it on standard input.');

            return Command::FAILURE;
        }

        $result = \ConfigboxSecretRotation::rotate($oldSecret, $dryRun);

        foreach ($result['columns'] as $column => $count) {
            $io->text($column . ': ' . $count);
        }

        if ($result['current']) {
            $io->text($result['current'] . ' value(s) are on the current secret already and stay as they are.');
        }

        if (!$result['ok']) {
            foreach ($result['problems'] as $problem) {
                $io->error($problem);
            }
            if ($result['failed']) {
                $io->error('Nothing was changed.');
            }

            return Command::FAILURE;
        }

        if ($result['rotated'] === 0) {
            $io->success('No credential is encrypted with the old secret - nothing to do.');

            return Command::SUCCESS;
        }

        if ($dryRun) {
            $io->success($result['rotated'] . ' stored credential(s) open with the old secret and would be re-encrypted. Nothing was changed.');
        } else {
            $io->success($result['rotated'] . ' stored credential(s) re-encrypted with the current encryption key.');
        }

        $io->note('Sign-in backup codes were made with the old secret and no longer work - people who use them make new ones in their account.');

        return Command::SUCCESS;
    }
}
