<?php

namespace Rovexo\Cbx\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `configbox:api:export` — writes the API description in the three forms people consume.
 *
 * All three come from ONE source, the OpenAPI document, so they cannot describe different APIs. The
 * command exists because the HTTP endpoint that serves that document needs a bearer token, which is
 * right for a live API and wrong for "give me a file I can email to an integrator".
 *
 * Mirrors the Joomla wrapper (ApiExportCommand) one for one — minus its --live-site guidance:
 * Magento knows its base URL from core_config_data, so a CLI export carries correct URLs with no
 * extra flags (the empty/placeholder warning stays as a safety net).
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ApiExportCommand extends AbstractConfigboxCommand
{
    /**
     * Configures the command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('configbox:api:export');
        $this->addOption(
            'dir',
            'd',
            InputOption::VALUE_REQUIRED,
            'Where to write. Defaults to the current directory. A trailing slash is fine.'
        );
        $this->addOption(
            'fragment',
            null,
            InputOption::VALUE_NONE,
            'Write the HTML without its document wrapper, for embedding in a page that has its own <head>.'
        );
        $this->addOption(
            'format',
            'f',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'openapi, postman or html. Repeat for several; omit for all three.'
        );
        $this->setDescription('Export the API description as OpenAPI, a Postman collection and an HTML reference');
        $this->setHelp(
            <<<'HELP'
The <info>%command.name%</info> command writes this store's API description in the three forms people
actually consume.

  <info>bin/magento %command.name% --dir=./api-docs</info>
  <info>bin/magento %command.name% -f postman -d /tmp</info>

<comment>openapi.json</comment> — OpenAPI 3.1, every schema inlined so it resolves offline. Import it into Postman,
Insomnia, Bruno, Swagger UI, Redoc or a client generator.

<comment>configbox.postman_collection.json</comment> — a Postman Collection v2.1, ready to run: bearer auth wired to a
`cbxToken` variable, `{{baseUrl}}` already pointing at this store, path parameters as real Postman
variables, and folders carrying each group's description. Import, paste a token, send.

<comment>api-reference.html</comment> — one self-contained page: every endpoint, every request and response field,
with descriptions. No CDN, no network — it renders from a memory stick. Add <info>--fragment</info> to write it
without the document wrapper (as <comment>api-reference.fragment.html</comment>), for embedding in a docs site or any
page that supplies its own <head>.

<comment>THE DOCUMENT DESCRIBES THIS STORE.</comment> The entity list, the active languages and the base URL come from
the live install, so an export from a store with custom entities documents those too. What it does NOT
carry is your data — only shapes. The base URL comes from Magento's own configuration
(<comment>web/secure/base_url</comment>), so no extra flag is needed under CLI.

Mint a token for whoever receives this with <info>configbox:token:mint</info>, and give them the narrowest
scope that works.

Exit codes:
  <info>0</info>  the files were written
  <info>1</info>  an unknown --format, the directory could not be created, the description could not be built or
     a file could not be written, or a mistyped option or a missing argument
  <info>2</info>  AI agents, procurement and API is not part of the CBX licence (one stderr line addon_required: ai)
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

        $this->bootKenedo();

        $dir     = $this->normaliseDir((string)($input->getOption('dir') ?: getcwd()));
        $formats = (array)$input->getOption('format');

        if (!$formats) {
            $formats = ['openapi', 'postman', 'html'];
        }

        $unknown = array_diff($formats, ['openapi', 'postman', 'html']);

        if ($unknown) {
            $io->error('Unknown format(s): ' . implode(', ', $unknown) . '. Known: openapi, postman, html.');

            return Command::FAILURE;
        }

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            $io->error('Could not create the output directory: ' . $dir);

            return Command::FAILURE;
        }

        try {
            // Built once and shared, so the three artifacts cannot disagree with each other.
            $document = \ConfigboxOpenApiHelper::buildDocument();
        } catch (\Throwable $e) {
            $io->error('Could not build the OpenAPI document: ' . $e->getMessage());

            return Command::FAILURE;
        }

        // Magento resolves its base URL from configuration even under CLI, so this warning should
        // never fire — it stays as a safety net in case the store config is broken.
        $exportedBase = $document['servers'][0]['variables']['baseUrl']['default'] ?? '';

        if ($exportedBase === '') {
            $io->warning(
                'The base URL of this store could not be determined, so the URLs in the export are '
                . 'empty. Check web/secure/base_url in the Magento configuration and export again.'
            );
        }

        $written = [];

        try {
            if (\in_array('openapi', $formats, true)) {
                $written[] = $this->write(
                    $this->joinPath($dir, 'openapi.json'),
                    json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            if (\in_array('postman', $formats, true)) {
                $written[] = $this->write(
                    $this->joinPath($dir, 'configbox.postman_collection.json'),
                    json_encode(
                        \ConfigboxPostmanHelper::buildCollection($document),
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    )
                );
            }

            if (\in_array('html', $formats, true)) {
                $fragment  = (bool)$input->getOption('fragment');
                $written[] = $this->write(
                    $this->joinPath($dir, 'api-reference' . ($fragment ? '.fragment' : '') . '.html'),
                    \ConfigboxApiHtmlHelper::render($document, $fragment)
                );
            }
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $operations = 0;

        foreach ($document['paths'] as $path) {
            $operations += \count($path);
        }

        $io->success('Exported ' . $operations . ' operations across ' . \count($document['tags']) . ' groups.');

        $rows = [];

        foreach ($written as $file) {
            $rows[] = [basename($file), $this->humanSize(filesize($file)), $file];
        }

        $io->table(['File', 'Size', 'Path'], $rows);

        return Command::SUCCESS;
    }

    /**
     * Writes one file, throwing on failure.
     *
     * @param string $file    Absolute path to write.
     * @param string $content What to write.
     *
     * @return string The path written.
     */
    private function write(string $file, string $content): string
    {
        if (file_put_contents($file, $content) === false) {
            throw new \RuntimeException('Could not write ' . $file);
        }

        return $file;
    }

    /**
     * Tidies the `--dir` value so the paths built from it read like paths.
     *
     * `--dir tmp/` is the natural thing to type — shells complete directories with a trailing
     * slash — and concatenating a filename onto it produced `tmp//openapi.json`. Windows
     * separators are folded too, since the option is a free-text string.
     *
     * @param string $dir The raw option value.
     *
     * @return string Without a trailing separator — '/' and 'C:\' keep theirs, having nothing else.
     */
    private function normaliseDir(string $dir): string
    {
        $dir = str_replace('\\', '/', trim($dir));

        // Collapse runs of separators anywhere in the path, not only at the end.
        $dir = preg_replace('#(?<!^)/{2,}#', '/', $dir);

        // Interior and trailing `./` go; a LEADING `./` is meaningful to a reader and stays.
        $dir = preg_replace('#(?<=/)\./#', '', $dir);
        $dir = preg_replace('#(?<=.)/\.$#', '', $dir);

        $trimmed = rtrim($dir, '/');

        // Trimming a root leaves nothing to write into, so a bare root keeps its separator.
        return ($trimmed !== '' && !preg_match('#^[A-Za-z]:$#', $trimmed)) ? $trimmed : $dir;
    }

    /**
     * Joins a filename onto the output directory (the one value that legitimately keeps its
     * trailing separator is a root, which plain concatenation would double).
     *
     * @param string $dir  The normalised output directory.
     * @param string $file The filename to place in it.
     *
     * @return string
     */
    private function joinPath(string $dir, string $file): string
    {
        return rtrim($dir, '/') . '/' . $file;
    }

    /**
     * Formats a byte count for the summary table.
     *
     * @param int $bytes File size.
     *
     * @return string
     */
    private function humanSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }

        return round($bytes / 1024) . ' KB';
    }
}
