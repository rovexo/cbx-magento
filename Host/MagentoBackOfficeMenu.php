<?php

declare(strict_types=1);

namespace Rovexo\Cbx\Host;

use Rovexo\CbxCore\Framework\Platform\BackOfficeMenu;

/**
 * CBX's back-office menu is in Magento's own: the CBX flyout of the admin menu, with the product tree in it
 * (etc/adminhtml/menu.xml and the flyout's block). The pages have no column of their own beside the content.
 */
class MagentoBackOfficeMenu implements BackOfficeMenu
{
    public function getPlace(): string
    {
        return self::PLACE_HOST;
    }
}
