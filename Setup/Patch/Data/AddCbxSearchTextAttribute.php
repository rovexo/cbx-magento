<?php

namespace Rovexo\Cbx\Setup\Patch\Data;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * The product attribute `cbx_search_text`: ConfigBox's search document of the product (title, SKU, descriptions,
 * its lists, questions and answers, a store's own fields), one value per store view in that store's language.
 * Searchable, so Magento's Catalog Search finds a product by what its configurator offers; hidden everywhere else.
 * Written only by Model\Search\SiteSearchAdapter - never edit it by hand, the next change overwrites it.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class AddCbxSearchTextAttribute implements DataPatchInterface
{
    const ATTRIBUTE_CODE = 'cbx_search_text';

    private $moduleDataSetup;

    private $eavSetupFactory;

    public function __construct(ModuleDataSetupInterface $moduleDataSetup, EavSetupFactory $eavSetupFactory)
    {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->eavSetupFactory = $eavSetupFactory;
    }

    public function apply()
    {
        $eavSetup = $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);

        $eavSetup->addAttribute(Product::ENTITY, self::ATTRIBUTE_CODE, [
            'type' => 'text',
            'label' => 'ConfigBox search text',
            'input' => 'textarea',
            'required' => false,
            'global' => ScopedAttributeInterface::SCOPE_STORE,
            'visible' => false,
            'user_defined' => false,
            'searchable' => true,
            'search_weight' => 1,
            'filterable' => false,
            'comparable' => false,
            'visible_on_front' => false,
            'visible_in_advanced_search' => false,
            'used_in_product_listing' => false,
            'is_html_allowed_on_front' => false,
            'group' => '',
            'note' => 'Written by ConfigBox (Rovexo_Cbx, Model\Search\SiteSearchAdapter).',
        ]);

        return $this;
    }

    public static function getDependencies()
    {
        return [AddConfigboxProductIdAttribute::class];
    }

    public function getAliases()
    {
        return [];
    }
}
