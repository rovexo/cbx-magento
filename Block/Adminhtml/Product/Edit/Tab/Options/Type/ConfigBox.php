<?php

namespace Rovexo\Cbx\Block\Adminhtml\Product\Edit\Tab\Options\Type;

use Magento\Catalog\Block\Adminhtml\Product\Edit\Tab\Options\Type\AbstractType;

/**
 * Renderer stub for the 'rovexo' option group.
 *
 * This exists only to satisfy the `renderer` attribute of etc/product_options.xml, which
 * Magento\Catalog\Block\Adminhtml\Product\Edit\Tab\Options\Option::_prepareLayout() feeds
 * straight into addChild() for every registered option group. That block belongs to the
 * pre-UI-component options form and is reachable only through the legacy
 * `catalog/product/options` route — the 2.4 product form renders custom options from the UI
 * component modifier instead (see Plugin\Ui\DataProvider\Product\Form\Modifier
 * \CustomOptionsPlugin, which is where the ConfigBox product picker actually comes from).
 *
 * Deliberately template-less: the legacy form has no working ConfigBox surface, and pretending
 * otherwise is what the previous implementation did — its getCbProductHtml() looked the
 * mapping up with an empty string and could only ever return null.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class ConfigBox extends AbstractType
{
    /**
     * Option group name, as declared in etc/product_options.xml
     *
     * @var string
     */
    protected $_name = 'rovexo';
}
