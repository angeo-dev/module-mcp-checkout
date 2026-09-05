<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Controller\Webhook;

use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\PayLink\MollieProvider;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Mollie webhook. Mollie's model is fetch-back verification: the webhook body
 * carries only an id; the server fetches the resource over the authenticated
 * API and trusts ONLY that fetched state. A forged webhook can therefore at
 * worst trigger a lookup of a payment we already own — it cannot inject a
 * paid status.
 *
 * The order reference is parsed from the payment description written by
 * MollieProvider ("Order <increment_id>"), because Mollie payment links do
 * not pass metadata through to their payments.
 *
 * Endpoint: POST /angeo-mcp-checkout/webhook/mollie (set automatically as
 * webhookUrl on link creation).
 */
class Mollie extends AbstractWebhook
{
    public function __construct(
        HttpRequest $request,
        RawFactory $rawFactory,
        Config $config,
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        LoggerInterface $logger,
        private readonly MollieProvider $mollieProvider
    ) {
        parent::__construct($request, $rawFactory, $config, $orderRepository, $searchCriteriaBuilder, $logger);
    }

    protected function getProviderCode(): string
    {
        return 'mollie';
    }

    protected function handle(string $rawBody): string
    {
        // Mollie posts application/x-www-form-urlencoded: id=tr_xxx
        $paymentId = (string)$this->request->getPost('id');
        if ($paymentId === '') {
            parse_str($rawBody, $parsed);
            $paymentId = (string)($parsed['id'] ?? '');
        }
        if ($paymentId === '') {
            throw new \InvalidArgumentException('Mollie webhook without payment id.');
        }

        // Fetch-back over the authenticated API; this is the verification.
        $payment = $this->mollieProvider->fetchPayment($paymentId);

        if ((string)($payment['status'] ?? '') !== 'paid') {
            // Not paid (open/canceled/expired/failed): acknowledge, no action.
            return '';
        }

        $description = (string)($payment['description'] ?? '');
        if (!str_starts_with($description, MollieProvider::DESCRIPTION_PREFIX)) {
            throw new \InvalidArgumentException('Mollie payment description carries no order reference.');
        }

        $incrementId = trim(substr($description, strlen(MollieProvider::DESCRIPTION_PREFIX)));
        $this->markOrderPaid($incrementId);

        return '';
    }
}
