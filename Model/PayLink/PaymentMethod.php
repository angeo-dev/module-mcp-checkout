<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\PayLink;

use Magento\Payment\Model\Method\AbstractMethod;

/**
 * Offline placeholder payment method for agent pay-by-link checkout.
 *
 * The order is placed in pending-payment state; the actual payment happens on
 * the PSP-hosted page behind the generated link (Stripe / Mollie / Adyen).
 * No card or bank data ever touches Magento or the MCP transport — the agent
 * only relays an opaque URL. The matching PSP webhook flips the order to
 * processing once the customer has paid.
 *
 * AbstractMethod is deprecated upstream but remains the canonical base for
 * offline methods (core checkmo/banktransfer still use it as of 2.4.8); the
 * gateway Adapter brings no benefit for a method with no gateway commands.
 */
class PaymentMethod extends AbstractMethod
{
    public const CODE = 'angeo_mcp_paylink';

    /** @var string */
    protected $_code = self::CODE;

    /** @var bool */
    protected $_isOffline = true;

    /** @var bool */
    protected $_canUseInternal = true;

    /**
     * Visible in storefront checkout too when active; restrict with standard
     * payment restrictions if the method should be agent-only. See README.
     *
     * @var bool
     */
    protected $_canUseCheckout = true;
}
