<?php
namespace Rovexo\Cbx\Plugin\Quote;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Rovexo\Cbx\Model\Punchout\CartRegistry;

/**
 * "The customer's cart" is never a PunchOut session's cart (CartRegistry) - except for the browser that is
 * in that session, where it is the only one: the cart page asks for "my cart" over REST, too.
 */
class PunchoutCustomerCart
{
    /** @var CartRegistry */
    private $registry;

    public function __construct(CartRegistry $registry)
    {
        $this->registry = $registry;
    }

    /**
     * @param QuoteResource $subject
     * @param callable $proceed
     * @param Quote $quote
     * @param int $customerId
     * @return QuoteResource
     */
    public function aroundLoadByCustomerId(QuoteResource $subject, callable $proceed, $quote, $customerId)
    {
        $punchoutCarts = $this->registry->activeCartsOf((int) $customerId);

        if (!$punchoutCarts) {
            return $proceed($quote, $customerId);
        }

        $current = $this->registry->current();

        // As Magento's own, with one condition more.
        $select = $subject->getConnection()->select()
            ->from($subject->getMainTable())
            ->where('customer_id = ?', (int) $customerId)
            ->where('is_active = 1')
            ->order('updated_at DESC')
            ->limit(1);

        $storeIds = $quote->getSharedStoreIds();
        if ($storeIds !== ['*'] && $storeIds !== [0]) {
            $select->where('store_id IN (?)', $storeIds ?: [-1]);
        }

        if (in_array($current, $punchoutCarts, true)) {
            $select->where('entity_id = ?', $current);
        } else {
            $select->where('entity_id NOT IN (?)', $punchoutCarts);
        }

        $data = $subject->getConnection()->fetchRow($select);

        if ($data) {
            $quote->setData($data);
            $quote->setOrigData();
        }

        $subject->afterLoad($quote);

        return $subject;
    }
}
