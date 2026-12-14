<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model\Tool;

use Angeo\McpCheckout\Model\Tool\AddToCart;
use Angeo\McpCheckout\Model\Tool\ApplyCoupon;
use Angeo\McpCheckout\Model\Tool\CreateCart;
use Angeo\McpCheckout\Model\Tool\GetCart;
use Angeo\McpCheckout\Model\Tool\GetShippingMethods;
use Angeo\McpCheckout\Model\Tool\PlaceOrder;
use Angeo\McpCheckout\Model\Tool\RemoveCoupon;
use Angeo\McpCheckout\Model\Tool\SetShippingInformation;
use Angeo\McpServer\Api\ToolAnnotationsInterface;
use Angeo\McpServer\Api\ToolInterface;
use PHPUnit\Framework\TestCase;

/**
 * Guards the metadata half of the MCP contract — the half a Connectors
 * Directory reviewer reads and an agent uses to decide whether to call a tool.
 *
 * Every assertion here is about declarations, not runtime, so the tools are
 * instantiated without their constructors: no Magento container, no database,
 * no service contracts. If a future refactor renames a tool, drops a title, or
 * quietly flips an annotation so it no longer matches documented behaviour,
 * this test fails before the release is tagged.
 */
class ToolContractTest extends TestCase
{
    /**
     * The published behaviour matrix, mirroring README "Tool annotations".
     * Any change here is a change to the public contract and must be released
     * as such.
     *
     * @return array<string, array{0: class-string, 1: string, 2: array<string, bool|string>}>
     */
    public static function toolProvider(): array
    {
        return [
            'create_cart' => [CreateCart::class, 'create_cart', [
                'title' => 'Create cart',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
            ]],
            'add_to_cart' => [AddToCart::class, 'add_to_cart', [
                'title' => 'Add item to cart',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
            ]],
            'get_cart' => [GetCart::class, 'get_cart', [
                'title' => 'Get cart contents',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ]],
            'apply_coupon' => [ApplyCoupon::class, 'apply_coupon', [
                'title' => 'Apply coupon code',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ]],
            'remove_coupon' => [RemoveCoupon::class, 'remove_coupon', [
                'title' => 'Remove coupon code',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ]],
            'get_shipping_methods' => [GetShippingMethods::class, 'get_shipping_methods', [
                'title' => 'Get shipping methods',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ]],
            'set_shipping_information' => [SetShippingInformation::class, 'set_shipping_information', [
                'title' => 'Set shipping information',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ]],
            'place_order' => [PlaceOrder::class, 'place_order', [
                'title' => 'Place order',
                'readOnlyHint' => false,
                'destructiveHint' => true,
                'idempotentHint' => false,
                'openWorldHint' => true,
            ]],
        ];
    }

    /**
     * @dataProvider toolProvider
     * @param class-string $class
     */
    public function testImplementsServerContracts(string $class): void
    {
        $tool = $this->makeTool($class);

        $this->assertInstanceOf(ToolInterface::class, $tool);
        $this->assertInstanceOf(ToolAnnotationsInterface::class, $tool);
    }

    /**
     * Tool names are cached by agents, so they are effectively a public API:
     * snake_case, stable, and exactly what the README documents.
     *
     * @dataProvider toolProvider
     * @param class-string $class
     */
    public function testNameIsStableAndSnakeCase(string $class, string $expectedName): void
    {
        $name = $this->makeTool($class)->getName();

        $this->assertSame($expectedName, $name);
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $name);
    }

    /**
     * @dataProvider toolProvider
     * @param class-string $class
     * @param array<string, bool|string> $expected
     */
    public function testAnnotationsMatchDocumentedBehaviour(
        string $class,
        string $name,
        array $expected
    ): void {
        $annotations = $this->makeTool($class)->getAnnotations();

        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $annotations, sprintf('%s is missing %s', $name, $key));
            $this->assertSame($value, $annotations[$key], sprintf('%s declares a wrong %s', $name, $key));
        }
    }

    /**
     * MCP clients show `title` in their UI; a missing title degrades to the raw
     * tool name and hurts tool selection. The server serialises it both at the
     * descriptor top level and inside annotations.
     *
     * @dataProvider toolProvider
     * @param class-string $class
     */
    public function testHasHumanReadableTitle(string $class): void
    {
        $annotations = $this->makeTool($class)->getAnnotations();

        $this->assertArrayHasKey('title', $annotations);
        $this->assertNotSame('', trim((string)$annotations['title']));
    }

    /**
     * A tool that writes must never claim readOnlyHint — the single annotation
     * error most likely to get a connector rejected.
     *
     * @dataProvider toolProvider
     * @param class-string $class
     * @param array<string, bool|string> $expected
     */
    public function testReadOnlyToolsDeclareNoDestructiveBehaviour(
        string $class,
        string $name,
        array $expected
    ): void {
        $annotations = $this->makeTool($class)->getAnnotations();
        $readOnly = (bool)($annotations['readOnlyHint'] ?? false);

        $this->assertSame((bool)$expected['readOnlyHint'], $readOnly);

        if ($readOnly) {
            $this->assertFalse(
                $annotations['destructiveHint'] ?? false,
                sprintf('%s claims to be read-only and destructive at once', $name)
            );
        }
    }

    /**
     * Descriptions are the agent's only cue for when to call a tool, so they
     * must be substantive rather than a restated name.
     *
     * @dataProvider toolProvider
     * @param class-string $class
     */
    public function testDescriptionIsSubstantive(string $class): void
    {
        $this->assertGreaterThan(60, strlen($this->makeTool($class)->getDescription()));
    }

    /**
     * @dataProvider toolProvider
     * @param class-string $class
     */
    public function testInputSchemaIsAnObjectSchema(string $class): void
    {
        $schema = $this->makeTool($class)->getInputSchema();

        $this->assertSame('object', $schema['type'] ?? null);
        $this->assertArrayHasKey('properties', $schema);
        $this->assertIsArray($schema['required'] ?? null);

        foreach ($schema['required'] ?? [] as $field) {
            if (is_array($schema['properties'])) {
                $this->assertArrayHasKey(
                    $field,
                    $schema['properties'],
                    sprintf('Required argument "%s" is not described in properties', $field)
                );
            }
        }
    }

    /**
     * A schema that accepts unknown properties gives a caller no signal that
     * it guessed an argument name wrong: the extra key is dropped in silence
     * and the call runs with a default. On a checkout tool that is the
     * difference between a mistyped address field and an order shipped to the
     * wrong place.
     *
     * @dataProvider toolProvider
     * @param class-string $class
     */
    public function testInputSchemaRejectsUnknownProperties(string $class): void
    {
        $schema = $this->makeTool($class)->getInputSchema();

        $this->assertFalse(
            $schema['additionalProperties'] ?? true,
            'Input schema must set additionalProperties to false'
        );
    }

    /**
     * Every argument needs a description or a constraint that carries its
     * meaning.
     *
     * A type says what shape a value has, never what it means: "string" does
     * not say whether a postcode is the destination's or the store's, or in
     * whose format. The model fills these arguments from these strings alone.
     *
     * @dataProvider toolProvider
     * @param class-string $class
     */
    public function testEveryArgumentCarriesItsMeaning(string $class): void
    {
        $tool = $this->makeTool($class);
        $schema = $tool->getInputSchema();
        $properties = $schema['properties'] ?? [];

        if ($properties instanceof \stdClass) {
            $properties = (array) $properties;
        }
        // Tools without arguments (create_cart) still make one assertion.
        $this->assertIsArray($properties);

        foreach ($properties as $field => $spec) {
            $carried = ($spec['description'] ?? '') !== ''
                || ($spec['enum'] ?? []) !== []
                || isset($spec['minimum'], $spec['maximum']);

            $this->assertTrue(
                $carried,
                sprintf('%s.%s has no description or constraints', $tool->getName(), $field)
            );
        }
    }

    public function testToolNamesAreUnique(): void
    {
        $names = [];
        foreach (self::toolProvider() as [$class]) {
            $names[] = $this->makeTool($class)->getName();
        }

        $this->assertSame($names, array_unique($names));
    }

    /**
     * place_order must not be callable without the total the user confirmed
     * (3.0.0). Dropping either argument from `required` would quietly turn the
     * confirmation back into a suggestion in the description.
     */
    public function testPlaceOrderRequiresConfirmedTotal(): void
    {
        $schema = $this->makeTool(PlaceOrder::class)->getInputSchema();

        $this->assertContains('confirmed_total', $schema['required']);
        $this->assertContains('confirmed_currency', $schema['required']);
        $this->assertSame('number', $schema['properties']['confirmed_total']['type']);
        $this->assertSame('^[A-Za-z]{3}$', $schema['properties']['confirmed_currency']['pattern']);
    }

    /**
     * @param class-string $class
     */
    private function makeTool(string $class): ToolInterface
    {
        /** @var ToolInterface $tool */
        $tool = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return $tool;
    }
}
