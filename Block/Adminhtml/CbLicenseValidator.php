<?php

namespace Rovexo\Cbx\Block\Adminhtml;

use Magento\Backend\Model\Auth\Session;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\Element\Template;

/**
 * Class CbLicenseValidator
 *
 * @category Rovexo
 * @package  Rovexo/Cbx
 * @author   Rovexo SIA <office@rovexo.com>
 * @license  https://www.configbox.at/eula ConfigBox License
 * @link     https://www.configbox.at
 */
class CbLicenseValidator extends Template
{
    protected $_authSession;
    protected $_backendUrl;
    protected $_formKey;

    /**
     * CbLicenseValidator constructor.
     *
     * @param Session          $authSession Session object
     * @param Template\Context $context     Context object
     * @param UrlInterface     $backendUrl  Backend URL object
     * @param FormKey          $formKey     FormKey object
     * @param array            $data        Data array
     */
    public function __construct(
        Session $authSession,
        Template\Context $context,
        UrlInterface $backendUrl,
        FormKey $formKey,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->_authSession = $authSession;
        $this->_backendUrl = $backendUrl;
        $this->_formKey = $formKey;
    }

    /**
     * Check if admin is logged in
     *
     * @return bool
     */
    public function isAdminLoggedIn()
    {
        return $this->_authSession->isLoggedIn();
    }

    /**
     * Whether the licence has expired, past its grace period: what the stored entitlement says
     * (ConfigboxLicense), without a call to the licence server.
     *
     * This block is on EVERY admin page, so nothing that goes wrong here may reach the page - also not
     * an \Error, which a component of another version than this module raises.
     *
     * @return bool
     */
    public function isCbLicenseExpired()
    {
        try {
            return \ConfigboxLicense::getState() === 'expired';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get License URL
     *
     * @return string
     */
    public function getLicenseUrl()
    {
        $params = [
            'option' => 'com_configbox',
            'controller' => 'adminlicense',
            'form_key' => $this->_formKey->getFormKey()
        ];
        return $this->_backendUrl->getUrl('configbox/admin/index', $params);
    }
}
