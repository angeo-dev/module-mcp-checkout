<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class PayLinkProvider implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'mollie', 'label' => 'Mollie (Payment Links)'],
            ['value' => 'stripe', 'label' => 'Stripe (Checkout Session)'],
            ['value' => 'adyen', 'label' => 'Adyen (Pay by Link)'],
        ];
    }
}
