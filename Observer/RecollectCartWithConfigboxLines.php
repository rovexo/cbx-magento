<?php
namespace Rovexo\Cbx\Observer;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * The cart page and the checkout open a cart with ConfigBox lines recalculated, as ConfigBox's own cart does: a price
 * changed in ConfigBox or an answer no longer sold counts at once (journey A07). Magento recalculates a cart by itself
 * only when one of its own products changes. The lines are brought up to date on the way (Observer\RefreshConfigboxLines).
 */
class RecollectCartWithConfigboxLines implements ObserverInterface
{
    /** @var CheckoutSession */
    protected $checkoutSession;

    /** @var CartRepositoryInterface */
    protected $cartRepository;

    /** @var RefreshConfigboxLines */
    protected $lines;

    /** @var LoggerInterface */
    protected $logger;

    public function __construct(CheckoutSession $checkoutSession, CartRepositoryInterface $cartRepository, RefreshConfigboxLines $lines, LoggerInterface $logger)
    {
        $this->checkoutSession = $checkoutSession;
        $this->cartRepository = $cartRepository;
        $this->lines = $lines;
        $this->logger = $logger;
    }

    public function execute(Observer $observer)
    {
        try {
            $quote = $this->checkoutSession->getQuote();
            if (!$quote->getId() || !$this->lines->hasConfigboxLine($quote)) {
                return;
            }
            $quote->setTotalsCollectedFlag(false)->collectTotals();
            $this->cartRepository->save($quote);
        } catch (\Throwable $e) {
            $this->logger->error('ConfigBox: recalculating the cart failed: ' . $e->getMessage());
        }
    }
}
