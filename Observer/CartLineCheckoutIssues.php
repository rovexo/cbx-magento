<?php

namespace Rovexo\Cbx\Observer;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote\Item;
use Rovexo\Cbx\Model\ComponentBoot;

/**
 * sales_quote_item_qty_set_after: a configured cart line that cannot be ordered as it is any more - a date that
 * lies outside its question's limits by now (ConfigboxCheckoutIssues, component 3.8.471) - carries an error.
 *
 * Magento does the rest with its own means, as for a line out of stock: the cart shows the message under the line,
 * the checkout page sends the customer back to the cart (Checkout\Controller\Index\Index asks getHasError()), and
 * QuoteValidator::validateBeforeSubmit() refuses the order on every way to place one - checkout, REST, GraphQL.
 * The error is worked out again whenever Magento checks the line (this event fires on every load), so it goes
 * as soon as the customer has changed the date.
 *
 * Not in the admin: staff ordering for a customer decide for the store, as with Model\OrderBlocker.
 *
 * A store steps in where it does on the other platforms: a question type's getCheckoutIssue() or the component's
 * event onConfigBoxGetCheckoutIssues(&$issues, $cartId), fired here for the line's ConfigBox cart.
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class CartLineCheckoutIssues implements ObserverInterface
{
    /** The origin of the errors this sets, so that they can be taken off again. */
    public const ORIGIN = 'rovexo_cbx';

    /** The error's code. */
    public const CODE = 1;

    /**
     * @var ComponentBoot
     */
    protected $boot;

    /**
     * @var State
     */
    protected $state;

    /**
     * @var string[] Position id => the line's text ('' for none), for this request: Magento sets a line's
     *               quantity several times per request
     */
    protected $memo = [];

    /**
     * @param ComponentBoot $boot
     * @param State         $state
     */
    public function __construct(ComponentBoot $boot, State $state)
    {
        $this->boot = $boot;
        $this->state = $state;
    }

    /**
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        /** @var Item $item */
        $item = $observer->getEvent()->getItem();

        if (!$item instanceof Item || !$item->getOptionByCode('option_ids') || $this->isAdmin()) {
            return;
        }

        $positionId = $this->positionIdOf($item);

        if ($positionId === 0) {
            return;
        }

        // GraphQL and the command line get here without ConfigBox.
        if (!$this->boot->ensure('the check that a configured cart line can still be ordered, which then is not made')) {
            return;
        }

        $text = $this->issueText($positionId);
        $quote = $item->getQuote();

        $item->removeErrorInfosByParams(['origin' => self::ORIGIN]);

        if ($text !== '') {
            $item->addErrorInfo(self::ORIGIN, self::CODE, $text);
            if ($quote) {
                $quote->addErrorInfo('error', self::ORIGIN, self::CODE, $this->intro());
            }
            return;
        }

        if ($quote && !$this->anotherLineHasIssue($quote, $item)) {
            $quote->removeErrorInfosByParams('error', ['origin' => self::ORIGIN]);
        }
    }

    /**
     * @param Item $item
     *
     * @return int The ConfigBox line (cart position) of this cart line, 0 for a line without one
     */
    protected function positionIdOf(Item $item): int
    {
        foreach (explode(',', (string) $item->getOptionByCode('option_ids')->getValue()) as $optionId) {
            $stored = $item->getOptionByCode('option_' . $optionId);
            $value = $stored ? (string) $stored->getValue() : '';

            // Only a ConfigBox option stores this; other options are not decoded.
            if (strpos($value, '"position_id"') === false) {
                continue;
            }

            $configInfo = json_decode($value, true);

            if (is_array($configInfo) && !empty($configInfo['position_id'])) {
                return (int) $configInfo['position_id'];
            }
        }

        return 0;
    }

    /**
     * @param int $positionId
     *
     * @return string What stands against ordering the line, in words ('' for nothing): each issue without the
     *                product's title, which the cart line shows already
     */
    protected function issueText(int $positionId): string
    {
        if (isset($this->memo[$positionId])) {
            return $this->memo[$positionId];
        }

        $issues = \ConfigboxCheckoutIssues::getForPosition($positionId);

        // The store's own issues, as for a whole cart on the other platforms; only this line's are kept.
        $cartId = $this->cartIdOf($positionId);
        \KenedoObserver::triggerEvent('onConfigBoxGetCheckoutIssues', [&$issues, $cartId]);

        $parts = [];
        foreach ($issues as $issue) {
            if ((int) ($issue['positionId'] ?? $positionId) !== $positionId) {
                continue;
            }
            $parts[] = \ConfigboxCheckoutIssues::describe($issue + ['questionTitle' => '', 'selectionText' => '', 'message' => '']);
        }

        return $this->memo[$positionId] = implode(' ', $parts);
    }

    /**
     * @param int $positionId
     *
     * @return int The ConfigBox cart the line belongs to
     */
    protected function cartIdOf(int $positionId): int
    {
        $db = \KenedoPlatform::getDb();
        $db->setPreparedQuery('SELECT `cart_id` FROM `#__configbox_cart_positions` WHERE `id` = :id', ['id' => $positionId]);

        return (int) $db->loadResult();
    }

    /**
     * @return string The sentence over the cart: the component's, so that a store's overrides.ini changes it here too
     */
    protected function intro(): string
    {
        return \KText::_('CHECKOUT_ISSUES_INTRO', 'Something in your cart can no longer be ordered as it is. Please change it first.');
    }

    /**
     * @param \Magento\Quote\Model\Quote $quote
     * @param Item                       $except
     *
     * @return bool Whether another line of the cart still carries an error of this check
     */
    protected function anotherLineHasIssue($quote, Item $except): bool
    {
        foreach ($quote->getAllItems() as $other) {
            if ($other === $except) {
                continue;
            }
            foreach ($other->getErrorInfos() as $info) {
                if (($info['origin'] ?? null) === self::ORIGIN) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return bool Whether this request is the admin's
     */
    protected function isAdmin(): bool
    {
        try {
            return $this->state->getAreaCode() === Area::AREA_ADMINHTML;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
