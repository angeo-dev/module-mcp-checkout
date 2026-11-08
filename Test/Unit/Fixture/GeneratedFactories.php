<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

// Magento generates these classes at compile time. Unit tests run without that step.
// phpcs:disable
namespace Magento\Quote\Api\Data {
    if (!class_exists(PaymentInterfaceFactory::class)) {
        class PaymentInterfaceFactory
        {
            public function create()
            {
                return null;
            }
        }
    }

    if (!class_exists(CartItemInterfaceFactory::class)) {
        class CartItemInterfaceFactory
        {
            public function create()
            {
                return null;
            }
        }
    }
}

namespace Magento\Quote\Model {
    if (!class_exists(QuoteIdMaskFactory::class)) {
        class QuoteIdMaskFactory
        {
            public function create()
            {
                return null;
            }
        }
    }
}

namespace Magento\Framework\Controller\Result {
    if (!class_exists(RawFactory::class)) {
        class RawFactory
        {
            public function create()
            {
                return null;
            }
        }
    }
}
