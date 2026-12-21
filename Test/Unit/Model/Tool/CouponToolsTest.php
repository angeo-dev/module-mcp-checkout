<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model\Tool;

use Angeo\McpCheckout\Model\CartFormatter;
use Angeo\McpCheckout\Model\CartResolver;
use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\Tool\ApplyCoupon;
use Angeo\McpCheckout\Model\Tool\RemoveCoupon;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CouponManagementInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CouponToolsTest extends TestCase
{
    private CouponManagementInterface&MockObject $coupons;
    private StoreInterface&MockObject $store;

    protected function setUp(): void
    {
        $this->coupons = $this->createMock(CouponManagementInterface::class);
        $this->store = $this->createMock(StoreInterface::class);
        $this->store->method('getId')->willReturn(1);
    }

    public function testApplySetsTheTrimmedCodeAndReturnsTheCart(): void
    {
        $this->coupons->expects($this->once())->method('set')->with($this->identicalTo(42), 'H20');

        $result = $this->applyTool(2)->execute(['cart_id' => 'masked', 'coupon_code' => ' H20 '], $this->store);

        $this->assertSame(['cart' => ['grand_total' => 2.1]], $result);
    }

    public function testApplyOnAnEmptyCartChangesNothing(): void
    {
        $this->coupons->expects($this->never())->method('set');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The cart is empty.');

        $this->applyTool(0)->execute(['cart_id' => 'masked', 'coupon_code' => 'H20'], $this->store);
    }

    public function testApplyPassesMagentosInvalidCodeMessageToTheAgent(): void
    {
        $this->coupons->expects($this->once())->method('set')->willThrowException(
            new NoSuchEntityException(__("The coupon code isn't valid. Verify the code and try again."))
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("The coupon code isn't valid.");

        $this->applyTool(1)->execute(['cart_id' => 'masked', 'coupon_code' => 'NOPE'], $this->store);
    }

    public function testARejectedCodeKeepsTheCodeAlreadyApplied(): void
    {
        $this->coupons->method('get')->with($this->identicalTo(42))->willReturn('SAVE10');
        $codes = [];
        $this->coupons->expects($this->exactly(2))->method('set')->willReturnCallback(
            function (int $cartId, string $code) use (&$codes): bool {
                $codes[] = $code;
                if ($code === 'WRONG') {
                    throw new NoSuchEntityException(__("The coupon code isn't valid. Verify the code and try again."));
                }
                return true;
            }
        );

        try {
            $this->applyTool(1)->execute(['cart_id' => 'masked', 'coupon_code' => 'WRONG'], $this->store);
            $this->fail('The invalid code was accepted.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("The coupon code isn't valid.", $e->getMessage());
        }

        $this->assertSame(['WRONG', 'SAVE10'], $codes);
    }

    public function testApplyRefusesACodeOfOnlySpaces(): void
    {
        $this->coupons->expects($this->never())->method('set');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required argument: "coupon_code".');

        $this->applyTool(1)->execute(['cart_id' => 'masked', 'coupon_code' => '   '], $this->store);
    }

    public function testRemoveDropsAnAppliedCode(): void
    {
        $this->coupons->method('get')->with($this->identicalTo(42))->willReturn('H20');
        $this->coupons->expects($this->once())->method('remove')->with($this->identicalTo(42));

        $this->removeTool()->execute(['cart_id' => 'masked'], $this->store);
    }

    public function testRemoveOnACartWithoutACodeChangesNothing(): void
    {
        $this->coupons->method('get')->willReturn(null);
        $this->coupons->expects($this->never())->method('remove');

        $result = $this->removeTool()->execute(['cart_id' => 'masked'], $this->store);

        $this->assertSame(['cart' => ['grand_total' => 2.1]], $result);
    }

    public function testSchemasRequireTheCartAndTheCode(): void
    {
        $apply = $this->applyTool(1)->getInputSchema();
        $remove = $this->removeTool()->getInputSchema();

        $this->assertSame(['cart_id', 'coupon_code'], $apply['required']);
        $this->assertSame(['cart_id', 'coupon_code'], array_keys($apply['properties']));
        $this->assertSame(['cart_id'], $remove['required']);
        $this->assertSame(['cart_id'], array_keys($remove['properties']));
    }

    private function applyTool(int $itemsCount): ApplyCoupon
    {
        return new ApplyCoupon(
            $this->config(),
            $this->createMock(LoggerInterface::class),
            $this->resolver($itemsCount),
            $this->formatter(),
            $this->coupons
        );
    }

    private function removeTool(): RemoveCoupon
    {
        return new RemoveCoupon(
            $this->config(),
            $this->createMock(LoggerInterface::class),
            $this->resolver(1),
            $this->formatter(),
            $this->coupons
        );
    }

    private function config(): Config&MockObject
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);

        return $config;
    }

    private function resolver(int $itemsCount): CartResolver&MockObject
    {
        $quote = $this->createMock(CartInterface::class);
        $quote->method('getId')->willReturn('42');
        $quote->method('getItemsCount')->willReturn($itemsCount);

        $resolver = $this->createMock(CartResolver::class);
        $resolver->method('getQuoteByMaskedId')->with('masked', 1)->willReturn($quote);

        return $resolver;
    }

    private function formatter(): CartFormatter&MockObject
    {
        $formatter = $this->createMock(CartFormatter::class);
        $formatter->method('format')->willReturn(['grand_total' => 2.1]);

        return $formatter;
    }
}
