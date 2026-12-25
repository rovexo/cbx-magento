<?php
namespace Rovexo\Cbx\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Rovexo\Cbx\Model\BuyRequest\ConfigurationApplier;
use Rovexo\Cbx\Model\Cart\LiveConfiguration;

/**
 * sales_quote_collect_totals_before on the storefront: each ConfigBox line of the cart is brought up to date with what
 * ConfigBox prices now, for the customer signed in (journeys A07, B08, B13) - a price changed in ConfigBox, a group's
 * own prices after signing in, an answer that is no longer sold. Magento then prices the line from it
 * (CbConfigurator::getOptionPrice()), and an order copies the line as it stands: the order keeps it.
 */
class RefreshConfigboxLines implements ObserverInterface
{
    /** @var ConfigurationApplier */
    protected $applier;

    /** @var LiveConfiguration */
    protected $live;

    public function __construct(ConfigurationApplier $applier, LiveConfiguration $live)
    {
        $this->applier = $applier;
        $this->live = $live;
    }

    public function execute(Observer $observer)
    {
        $quote = $observer->getEvent()->getData('quote');

        if (!$quote instanceof Quote || !$this->hasConfigboxLine($quote) || !$this->live->isAvailable()) {
            return;
        }

        foreach ($quote->getAllItems() as $item) {
            foreach ((array) $item->getOptions() as $option) {
                if (strpos((string) $option->getCode(), 'option_') !== 0 || strpos((string) $option->getValue(), '"position_id"') === false) {
                    continue;
                }
                $configInfo = json_decode((string) $option->getValue(), true);
                if (!is_array($configInfo)) {
                    continue;
                }
                $fresh = $this->applier->refreshConfigInfo($item->getProduct(), $configInfo);
                if ($fresh !== null) {
                    $value = json_encode($fresh);
                    if ($value !== $option->getValue()) {
                        $option->setValue($value);
                    }
                }
            }
        }
    }

    /**
     * Saves booting ConfigBox for a cart without any ConfigBox line.
     *
     * @param Quote $quote
     * @return bool
     */
    public function hasConfigboxLine(Quote $quote)
    {
        foreach ($quote->getAllItems() as $item) {
            foreach ((array) $item->getOptions() as $option) {
                if (strpos((string) $option->getCode(), 'option_') === 0 && strpos((string) $option->getValue(), '"position_id"') !== false) {
                    return true;
                }
            }
        }
        return false;
    }
}
