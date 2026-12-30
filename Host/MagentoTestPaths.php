<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Rovexo\CbxCore\Framework\Platform\TestPaths;

/**
 * Where the development mocks and the test automation's fixture servers answer, below the site's URL. Magento serves only pub/, and
 * refuses a POST without its form key before CBX sees it, so the dev site's customization module (Rovexo_CbxCustomizations) serves
 * the component's build/*-mock/server.php and the receivers on routes of its own. No shop has those routes; the mocks are used only on
 * development hosts, and the test automation controller is absent from release packages.
 */
class MagentoTestPaths implements TestPaths
{
    public function getAiMockPath(): string
    {
        return '/cbxaimock/index/index?p=';
    }

    public function getLicenceMockPath(): string
    {
        return '/cbxlicencemock/index/index?p=';
    }

    public function getViesMockPath(): string
    {
        return '/cbxviesmock/index/index?p=/check-vat-number';
    }

    public function getTestReceiverPath(): string
    {
        return '/cbxtestreceiver/index/index?';
    }
}
