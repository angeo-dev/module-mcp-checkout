<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Controller\Webhook;

use Angeo\McpCheckout\Controller\Webhook\Adyen;
use Angeo\McpCheckout\Controller\Webhook\Mollie;
use Angeo\McpCheckout\Controller\Webhook\Stripe;
use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\PayLink\MollieProvider;
use Angeo\McpCheckout\Model\PayLink\PaymentMethod as PayLinkMethod;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\DataObject;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once dirname(__DIR__, 2) . '/Fixture/GeneratedFactories.php';

/**
 * A forged webhook is how an unpaid order would become "paid".
 */
class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_test';
    private const ADYEN_KEY = '00112233445566778899aabbccddeeff';

    /** @var Order&MockObject */
    private $order;

    /** @var OrderRepositoryInterface&MockObject */
    private $orders;

    /** @var HttpRequest&MockObject */
    private $request;

    private string $header = '';

    private string $body = '';

    private int $status = 0;

    private string $orderState = Order::STATE_PENDING_PAYMENT;

    protected function setUp(): void
    {
        $this->order = $this->createMock(Order::class);
        $this->order->method('getPayment')->willReturn(new DataObject(['method' => PayLinkMethod::CODE]));
        $this->order->method('getState')->willReturnCallback(fn (): string => $this->orderState);
        $this->order->method('getConfig')->willReturn(
            $this->createConfiguredMock(Order\Config::class, ['getStateDefaultStatus' => 'processing'])
        );

        $list = $this->createMock(OrderSearchResultInterface::class);
        $list->method('getItems')->willReturnCallback(fn (): array => [$this->order]);
        $this->orders = $this->createMock(OrderRepositoryInterface::class);
        $this->orders->method('getList')->willReturn($list);

        $this->request = $this->createMock(HttpRequest::class);
        $this->request->method('getHeader')->willReturnCallback(fn (): string => $this->header);
        $this->request->method('getContent')->willReturnCallback(fn (): string => $this->body);
    }

    /**
     * @return array<int, mixed>
     */
    private function dependencies(string $secret): array
    {
        $raw = $this->createMock(Raw::class);
        $raw->method('setHttpResponseCode')->willReturnCallback(function (int $code) use ($raw) {
            $this->status = $code;

            return $raw;
        });
        $raw->method('setContents')->willReturnSelf();
        $rawFactory = $this->createMock(RawFactory::class);
        $rawFactory->method('create')->willReturn($raw);

        $config = $this->createMock(Config::class);
        $config->method('isPayLinkEnabled')->willReturn(true);

        $criteria = $this->createMock(SearchCriteriaBuilder::class);
        $criteria->method('addFilter')->willReturnSelf();
        $criteria->method('setPageSize')->willReturnSelf();
        $criteria->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn($secret === '' ? '' : 'encrypted');
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturn($secret);

        return [
            $this->request,
            $rawFactory,
            $config,
            $this->orders,
            $criteria,
            $this->createMock(LoggerInterface::class),
            $scopeConfig,
            $encryptor,
        ];
    }

    private function stripeEvent(string $paymentStatus = 'paid'): string
    {
        return (string)json_encode([
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'payment_status' => $paymentStatus,
                'metadata' => ['order_increment_id' => '000000005'],
            ]],
        ]);
    }

    private function callStripe(string $body, string $signedWith, ?int $timestamp = null, string $secret = self::SECRET): void
    {
        $timestamp ??= time();
        $this->body = $body;
        $this->header = sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $body, $signedWith));
        (new Stripe(...$this->dependencies($secret)))->execute();
    }

    public function testValidStripeEventMarksTheOrderPaid(): void
    {
        $this->orders->expects($this->once())->method('save');

        $this->callStripe($this->stripeEvent(), self::SECRET);

        $this->assertSame(200, $this->status);
    }

    public function testForgedStripeSignatureIsRejected(): void
    {
        $this->orders->expects($this->never())->method('save');

        $this->callStripe($this->stripeEvent(), 'attacker-secret');

        $this->assertSame(400, $this->status);
    }

    public function testChangedStripeBodyIsRejected(): void
    {
        $this->orders->expects($this->never())->method('save');
        $timestamp = time();
        $this->body = $this->stripeEvent();
        $this->header = sprintf(
            't=%d,v1=%s',
            $timestamp,
            hash_hmac('sha256', $timestamp . '.' . $this->stripeEvent('unpaid'), self::SECRET)
        );

        (new Stripe(...$this->dependencies(self::SECRET)))->execute();

        $this->assertSame(400, $this->status);
    }

    public function testReplayedOldStripeEventIsRejected(): void
    {
        $this->orders->expects($this->never())->method('save');

        $this->callStripe($this->stripeEvent(), self::SECRET, time() - 3600);

        $this->assertSame(400, $this->status);
    }

    public function testMissingStripeSecretIsRejected(): void
    {
        $this->orders->expects($this->never())->method('save');

        $this->callStripe($this->stripeEvent(), '', null, '');

        $this->assertSame(400, $this->status);
    }

    /**
     * decrypt() returns '' for an unreadable value. An empty key is one anyone can use.
     */
    public function testUnreadableStripeSecretIsRejected(): void
    {
        $this->orders->expects($this->never())->method('save');
        $dependencies = $this->dependencies('');
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn('stored-but-unreadable');
        $dependencies[6] = $scopeConfig;
        $timestamp = time();
        $this->body = $this->stripeEvent();
        $this->header = sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $this->body, ''));

        (new Stripe(...$dependencies))->execute();

        $this->assertSame(400, $this->status);
    }

    public function testPaymentForACancelledOrderIsLoggedAndTheOrderIsNotTouched(): void
    {
        $this->orderState = Order::STATE_CANCELED;
        $this->orders->expects($this->never())->method('save');
        $dependencies = $this->dependencies(self::SECRET);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('refund'));
        $dependencies[5] = $logger;
        $timestamp = time();
        $this->body = $this->stripeEvent();
        $this->header = sprintf(
            't=%d,v1=%s',
            $timestamp,
            hash_hmac('sha256', $timestamp . '.' . $this->body, self::SECRET)
        );

        (new Stripe(...$dependencies))->execute();

        $this->assertSame(200, $this->status);
    }

    /**
     * @param array<string, mixed> $payment
     */
    private function callMollie(array $payment): void
    {
        $provider = $this->createMock(MollieProvider::class);
        $provider->method('fetchPayment')->willReturn($payment);
        $this->request->method('getPost')->willReturn('tr_abc');
        $dependencies = array_slice($this->dependencies(self::SECRET), 0, 6);
        $dependencies[] = $provider;

        (new Mollie(...$dependencies))->execute();
    }

    public function testPaidMolliePaymentMarksTheOrderPaid(): void
    {
        $this->orders->expects($this->once())->method('save');

        $this->callMollie(['status' => 'paid', 'description' => 'Order 000000005']);

        $this->assertSame(200, $this->status);
    }

    /**
     * Mollie sends only an id. The state comes from the authenticated API, so a
     * forged call cannot claim a payment that did not happen.
     */
    public function testForgedMollieCallForAnUnpaidPaymentChangesNothing(): void
    {
        $this->orders->expects($this->never())->method('save');

        $this->callMollie(['status' => 'open', 'description' => 'Order 000000005']);

        $this->assertSame(200, $this->status);
    }

    public function testMolliePaymentFromAnotherSourceIsRejected(): void
    {
        $this->orders->expects($this->never())->method('save');

        $this->callMollie(['status' => 'paid', 'description' => 'Invoice 123']);

        $this->assertSame(400, $this->status);
    }

    public function testUnpaidStripeSessionDoesNotMarkTheOrderPaid(): void
    {
        $this->orders->expects($this->never())->method('save');

        $this->callStripe($this->stripeEvent('unpaid'), self::SECRET);

        $this->assertSame(200, $this->status);
    }

    public function testRepeatedEventDoesNotTouchAProcessedOrder(): void
    {
        $this->orderState = Order::STATE_PROCESSING;
        $this->orders->expects($this->never())->method('save');

        $this->callStripe($this->stripeEvent(), self::SECRET);

        $this->assertSame(200, $this->status);
    }

    public function testOrderWithAnotherPaymentMethodIsNotTouched(): void
    {
        $this->order = $this->createMock(Order::class);
        $this->order->method('getPayment')->willReturn(new DataObject(['method' => 'checkmo']));
        $this->order->method('getState')->willReturn(Order::STATE_NEW);
        $this->orders->expects($this->never())->method('save');

        $this->callStripe($this->stripeEvent(), self::SECRET);

        $this->assertSame(200, $this->status);
    }

    private function callAdyen(string $key, string $eventCode = 'AUTHORISATION', string $success = 'true'): void
    {
        $item = [
            'pspReference' => 'P1',
            'originalReference' => '',
            'merchantAccountCode' => 'ACME',
            'merchantReference' => '000000005',
            'amount' => ['value' => 4250, 'currency' => 'EUR'],
            'eventCode' => $eventCode,
            'success' => $success,
        ];
        $item['additionalData']['hmacSignature'] = base64_encode(hash_hmac(
            'sha256',
            implode(':', ['P1', '', 'ACME', '000000005', '4250', 'EUR', $eventCode, $success]),
            (string)hex2bin($key),
            true
        ));
        $this->body = (string)json_encode(['notificationItems' => [['NotificationRequestItem' => $item]]]);

        (new Adyen(...$this->dependencies(self::ADYEN_KEY)))->execute();
    }

    public function testValidAdyenNotificationMarksTheOrderPaid(): void
    {
        $this->orders->expects($this->once())->method('save');

        $this->callAdyen(self::ADYEN_KEY);

        $this->assertSame(200, $this->status);
    }

    public function testForgedAdyenSignatureIsRejected(): void
    {
        $this->orders->expects($this->never())->method('save');

        $this->callAdyen('ffffffffffffffffffffffffffffffff');

        $this->assertSame(400, $this->status);
    }

    public function testFailedAdyenAuthorisationDoesNotMarkTheOrderPaid(): void
    {
        $this->orders->expects($this->never())->method('save');

        $this->callAdyen(self::ADYEN_KEY, 'AUTHORISATION', 'false');

        $this->assertSame(200, $this->status);
    }
}
