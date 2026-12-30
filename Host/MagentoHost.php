<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use InterfaceKenedoPlatform;
use KenedoPlatform;
use KenedoPlatformMagento2;
use Rovexo\CbxCore\Framework\Console\CommandLine;
use Rovexo\CbxCore\Framework\Http\ResponseDelivery;
use Rovexo\CbxCore\Framework\Platform\AccountGroups;
use Rovexo\CbxCore\Framework\Platform\AccountSecurity;
use Rovexo\CbxCore\Framework\Platform\BackOfficeMenu;
use Rovexo\CbxCore\Framework\Platform\BackOfficeSignIn;
use Rovexo\CbxCore\Framework\Platform\BackOfficeUsers;
use Rovexo\CbxCore\Framework\Platform\BringsOldPlatform;
use Rovexo\CbxCore\Framework\Platform\Csrf;
use Rovexo\CbxCore\Framework\Platform\DatabaseAccess;
use Rovexo\CbxCore\Framework\Platform\Document;
use Rovexo\CbxCore\Framework\Platform\ErrorHandling;
use Rovexo\CbxCore\Framework\Platform\HostCommerce;
use Rovexo\CbxCore\Framework\Platform\HostOrders;
use Rovexo\CbxCore\Framework\Platform\HostAccountOrders;
use Rovexo\CbxCore\Framework\Platform\HostPrices;
use Rovexo\CbxCore\Framework\Platform\HostSettings;
use Rovexo\CbxCore\Framework\Platform\HostTaxes;
use Rovexo\CbxCore\Framework\Platform\HostUsers;
use Rovexo\CbxCore\Framework\Platform\Languages;
use Rovexo\CbxCore\Framework\Platform\Mailer;
use Rovexo\CbxCore\Framework\Platform\Messages;
use Rovexo\CbxCore\Framework\Platform\Paths;
use Rovexo\CbxCore\Framework\Platform\SampleData;
use Rovexo\CbxCore\Framework\Platform\ResponseHead;
use Rovexo\CbxCore\Framework\Platform\SearchIndex;
use Rovexo\CbxCore\Framework\Platform\StaffRights;
use Rovexo\CbxCore\Framework\Platform\TestPaths;
use Rovexo\CbxCore\Framework\Platform\Urls;
use Rovexo\CbxCore\Framework\Runtime;

/**
 * Magento (2.4.4 and later) as the host of CBX. The component's external/kenedo/platforms/magento2/host.php gives it to
 * initKenedo(), which every part of the module calls.
 *
 * `KenedoPlatform::p()` still answers for templates and code of stores: with KenedoPlatformMagento2, which extends the
 * component's OldPlatform. What this host does not bring yet, that class answers; one contract after the other moves here.
 */
class MagentoHost implements BringsOldPlatform
{
    public function __construct(protected string $componentDir)
    {
    }

    public function getName(): string
    {
        // The name the component's platform folder and KenedoPlatform::getName() have
        return 'magento2';
    }

    public function getContractsVersion(): int
    {
        return 1;
    }

    public function getCustomizationDir(): string
    {
        // Without CBX's container: CBX asks for it while it makes its services
        return (new MagentoPaths())->getDirCustomization();
    }

    public function getServices(): array
    {
        return [
            Paths::class => MagentoPaths::class,
            Languages::class => MagentoLanguages::class,
            HostSettings::class => MagentoHostSettings::class,
            DatabaseAccess::class => MagentoDatabaseAccess::class,
            Urls::class => MagentoUrls::class,
            ResponseHead::class => MagentoResponseHead::class,
            ResponseDelivery::class => MagentoDelivery::class,
            AccountSecurity::class => MagentoAccountSecurity::class,
            BackOfficeUsers::class => MagentoBackOfficeUsers::class,
            StaffRights::class => MagentoStaffRights::class,
            HostUsers::class => MagentoHostUsers::class,
            BackOfficeSignIn::class => MagentoBackOfficeSignIn::class,
            HostPrices::class => MagentoPrices::class,
            BackOfficeMenu::class => MagentoBackOfficeMenu::class,
            AccountGroups::class => MagentoAccountGroups::class,
            Mailer::class => MagentoMailer::class,
            HostTaxes::class => MagentoTaxes::class,
            TestPaths::class => MagentoTestPaths::class,
            Csrf::class => MagentoCsrf::class,
            SearchIndex::class => MagentoSearchIndex::class,
            Messages::class => MagentoMessages::class,
            ErrorHandling::class => MagentoErrorHandling::class,
            SampleData::class => MagentoSampleData::class,
            HostCommerce::class => MagentoHostCommerce::class,
            Document::class => MagentoDocument::class,
            HostOrders::class => MagentoHostOrders::class,
            HostAccountOrders::class => MagentoAccountOrders::class,
            // Outside of a console, for the texts that name a command; on a console the one that runs takes its place
            CommandLine::class => static fn (): CommandLine => new CommandLine('php bin/magento'),
        ];
    }

    public function getOldPlatform(): InterfaceKenedoPlatform
    {
        require_once $this->componentDir . '/external/kenedo/platforms/magento2/general.php';

        return new KenedoPlatformMagento2();
    }

    public function start(): void
    {
        // setup:upgrade applies them (the module's recurring schema), never a visitor's request
        Runtime::applyUpdatesAtBoot(false);

        KenedoPlatform::p()->initialize();
    }
}
