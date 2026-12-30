<?php

namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Registry;
use Rovexo\Cbx\Model\Prepare;
use KenedoModel;

/**
 * Class CbPrice
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class CbPrice implements ObserverInterface
{
    /**
     * @var Registry
     */
    protected $_registry;

    /**
     * @var Prepare
     */
    protected $_prepare;

    /**
     * @param Registry $registry
     * @param Prepare $prepare
     */
    public function __construct(
        Registry $registry,
        Prepare $prepare
    ) {
        $this->_registry = $registry;
        $this->_prepare = $prepare;
    }

    /**
     * Implementation of execute() method
     *
     * A product page is often the first page of a new visitor, and the page Magento's full-page cache keeps for
     * everybody. The figure needs a configuration, so for a visitor without ConfigBox's cookie it is computed on the
     * component's provisional session (KSession::beginProvisional(), as its configurator page does): no session row
     * and no cookie. The temporary user, cart and configuration made on the way are left to ConfigBox's cleanup, like
     * those of any visitor who leaves. A visitor with a session computes it on their own, as before. A component
     * without provisional sessions (before 4.1.2) does it as before too.
     *
     * @param Observer $observer Observer object
     *
     * @return CbPrice
     */
    public function execute(Observer $observer)
    {
        $provisional = method_exists('KSession', 'beginProvisional') && \KSession::beginProvisional();
        try {
            return $this->addConfigboxPrice($observer);
        } finally {
            if ($provisional) {
                \KSession::endProvisional();
            }
        }
    }

    /**
     * Puts the ConfigBox figure of the product's configuration into Magento's price box configuration, see execute()
     *
     * @param Observer $observer Observer object
     *
     * @return CbPrice
     */
    protected function addConfigboxPrice(Observer $observer)
    {
        $priceConfigObj = $observer->getData('configObj')->getConfig();

        /** @var \Magento\Catalog\Model\Product $product */
        $product = $this->_registry->registry('current_product');

        $cbOption = '';
        foreach ($product->getOptions() as $option) {
            if ($option->getType() == 'configbox') {
                $cbOption = $option;
                break;
            }
        }

        if ($cbOption == '') {
            return $this;
        }

        // No figure where this customer may not see the product's prices (Model\PricesOnRequest).
        if (\Magento\Framework\App\ObjectManager::getInstance()->get(\Rovexo\Cbx\Model\PricesOnRequest::class)
            ->hidesPricesOfConfigboxProduct((int) $this->_prepare->getCbProductId($product->getId()))) {
            return $this;
        }

        if ($product->hasConfigureMode() && ($product->getConfigureMode() === true)) {

            $preConfiguredValues = $product->getPreconfiguredValues();
            $preConfiguredOptions = $preConfiguredValues->getOptions();
            $cbOptionData = json_decode($preConfiguredOptions[$cbOption->getOptionId()], true);

            $cbPriceData = [
                'prices' => [
                    'oldPrice' => [
                        'amount' => $cbOptionData['totalGross'],
                        'adjustments' => [],
                    ],
                    'basePrice' => [
                        'amount' => $cbOptionData['totalNet'],
                    ],
                    'finalPrice' => [
                        'amount' => $cbOptionData['totalGross'],
                    ]
                ],
                'type' => $cbOption->getPriceType(),
                'name' => $cbOption->getTitle(),
            ];
        } else {
            $mageProductId = $product->getId();
            $cbProdId = $this->_prepare->getCbProductId($mageProductId);

            $pageModel = KenedoModel::getModel('ConfigboxModelConfiguratorpage');
            $positionModel = KenedoModel::getModel('ConfigboxModelCartPosition');

            // The tax of this product's prices is Magento's own for it (Model\Pricing\HostProductNote)
            (new \Rovexo\Cbx\Model\Pricing\HostProductNote())->note((int) $cbProdId, (int) $mageProductId);

            // Rendering a product page is a READ. ensureProperCartEnvironment() returns the
            // position this visitor already has for this product — creating one only when there
            // is none, which the configurator on the same page needs anyway. The return value
            // used to be discarded and a fresh position created unconditionally underneath it,
            // so every product page view wrote TWO new rows to configbox_cart_positions: five
            // views in one session left ten. Bots, crawlers and cache misses grew the table for
            // nothing, and each view showed a price computed from a brand-new default position
            // rather than from the configuration the visitor already had.
            $positionId = $pageModel->ensureProperCartEnvironment($cbProdId);

            // createPosition() used to set the model's id as a side effect; taking the id from
            // ensureProperCartEnvironment() instead means setting it explicitly, or
            // getPositionDetails() throws "called without a set cart position id". Deliberately
            // NOT remembered ($remember = false): rendering a price should not rewrite the
            // visitor's session state.
            $positionModel->setId($positionId, false);

            $position = $positionModel->getPosition($positionId);
            $positionDetails = $positionModel->getPositionDetails($position);
            // One piece: Magento's price box shows the price of one, the component totals the whole line.
            $quantity = max(1, (int) $positionDetails->quantity);

            $cbPriceData = [
                'prices' => [
                    'oldPrice' => [
                        'amount' => $positionDetails->totalUnreducedGross / $quantity,
                        'adjustments' => [],
                    ],
                    'basePrice' => [
                        'amount' => $positionDetails->totalUnreducedNet / $quantity,
                    ],
                    'finalPrice' => [
                        'amount' => $positionDetails->totalUnreducedGross / $quantity,
                    ]
                ],
                'type' => $cbOption->getPriceType(),
                'name' => $cbOption->getTitle(),
            ];
        }

        $priceConfigObj[$cbOption->getOptionId()] = $cbPriceData;
        $observer->getData('configObj')->setConfig($priceConfigObj);

        return $this;
    }
}
