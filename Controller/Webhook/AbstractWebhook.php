<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Controller\Webhook;

use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\PayLink\PaymentMethod as PayLinkMethod;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

/**
 * Base for PSP webhooks that confirm pay-by-link payments.
 *
 * Security model:
 *  - each provider verifies authenticity its own way (Stripe HMAC signature,
 *    Adyen HMAC, Mollie fetch-back over authenticated API) — implemented in
 *    the concrete controllers;
 *  - the order transition is idempotent and gated: only pending/new orders
 *    placed with the paylink method are ever touched;
 *  - responses are minimal (200/400/503) and leak nothing.
 *
 * Scope note: this webhook marks the order paid (processing + comment). It
 * deliberately does NOT create invoices or handle captures/refunds — that
 * lifecycle belongs to the PSP's official Magento integration if the merchant
 * needs it. See README "Pay by Link".
 */
abstract class AbstractWebhook implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        protected readonly HttpRequest $request,
        protected readonly RawFactory $rawFactory,
        protected readonly Config $config,
        protected readonly OrderRepositoryInterface $orderRepository,
        protected readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        protected readonly LoggerInterface $logger
    ) {
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // PSP server-to-server calls carry no Magento form key; authenticity
        // is enforced by per-provider signature verification instead.
        return true;
    }

    public function execute(): ResultInterface
    {
        $result = $this->rawFactory->create();

        if (!$this->config->isPayLinkEnabled()) {
            return $result->setHttpResponseCode(404)->setContents('');
        }

        try {
            $handled = $this->handle((string)$this->request->getContent());
        } catch (\InvalidArgumentException $e) {
            // Verification failure or malformed payload: reject.
            $this->logger->warning(sprintf(
                '[Angeo_McpCheckout][webhook:%s] Rejected: %s',
                $this->getProviderCode(),
                $e->getMessage()
            ));

            return $result->setHttpResponseCode(400)->setContents('');
        } catch (\Throwable $e) {
            // Transient failure: ask the PSP to retry later.
            $this->logger->error(sprintf(
                '[Angeo_McpCheckout][webhook:%s] Error: %s',
                $this->getProviderCode(),
                $e->getMessage()
            ));

            return $result->setHttpResponseCode(503)->setContents('');
        }

        return $result
            ->setHttpResponseCode(200)
            ->setContents($handled);
    }

    /**
     * @param string $rawBody raw request body
     * @return string response body expected by the PSP ('' is fine for most)
     * @throws \InvalidArgumentException on verification/payload failure (→ 400)
     * @throws \RuntimeException on transient failure (→ 503, PSP retries)
     */
    abstract protected function handle(string $rawBody): string;

    abstract protected function getProviderCode(): string;

    /**
     * Idempotently marks a paylink order as paid. Unknown references and
     * already-processed orders are acknowledged silently (webhooks replay).
     */
    protected function markOrderPaid(string $incrementId): void
    {
        $order = $this->findOrder($incrementId);
        if ($order === null) {
            $this->logger->warning(sprintf(
                '[Angeo_McpCheckout][webhook:%s] Payment notification for unknown order "%s".',
                $this->getProviderCode(),
                $incrementId
            ));

            return;
        }

        // Only touch orders that this module placed with the paylink method.
        $method = (string)$order->getPayment()?->getMethod();
        if ($method !== PayLinkMethod::CODE) {
            return;
        }

        // The customer paid, but the order is gone. Nothing here can fix that, and
        // without this line nobody would know that money needs to go back.
        if (in_array($order->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED], true)) {
            $this->logger->error(sprintf(
                '[Angeo_McpCheckout][webhook:%s] Payment received for order #%s in state "%s". '
                . 'Check it with the payment provider; a refund may be needed.',
                $this->getProviderCode(),
                $incrementId,
                $order->getState()
            ));

            return;
        }

        // Idempotent: replayed webhooks and out-of-order notifications no-op.
        if (!in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)) {
            return;
        }

        $order->setState(Order::STATE_PROCESSING);
        $order->setStatus($order->getConfig()->getStateDefaultStatus(Order::STATE_PROCESSING));
        $order->addCommentToStatusHistory(
            sprintf('Payment confirmed via %s pay-by-link webhook.', $this->getProviderCode()),
            false,
            true
        );
        $this->orderRepository->save($order);

        $this->logger->info(sprintf(
            '[Angeo_McpCheckout] Order #%s marked paid via %s webhook.',
            $incrementId,
            $this->getProviderCode()
        ));
    }

    private function findOrder(string $incrementId): ?Order
    {
        if ($incrementId === '' || !preg_match('/^[A-Za-z0-9\-]{1,32}$/', $incrementId)) {
            return null;
        }

        $criteria = $this->searchCriteriaBuilder
            ->addFilter('increment_id', $incrementId)
            ->setPageSize(1)
            ->create();

        $items = $this->orderRepository->getList($criteria)->getItems();
        $order = array_shift($items);

        return $order instanceof Order ? $order : null;
    }
}
