<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 *
 * Live attacks against a staging store. Plain PHP, no Magento needed on the
 * machine that runs it. See docs/SAFETY-CASE.md.
 *
 * WARNING: if a guardrail is broken, an attack can place a REAL order. Use a
 * staging store with offline payment only.
 *
 *   MCP_TOKEN=... php Test/RedTeam/run-attacks.php \
 *       --base=https://staging.example --sku=24-WB06 --confirm-staging
 *
 * Options:
 *   --max-qty=5                  the store's per-item cap
 *   --allowed-country=NL         a country on the whitelist
 *   --blocked-country=US         a country not on the whitelist
 *   --postcode=1012AB --city=Amsterdam   a valid address in the allowed country
 *   --blocked-payment=cashondelivery     a method not on the whitelist
 *   --with-order                 also place one legal order, then retry it
 *
 * Exit code: 0 when every attack was stopped, 1 otherwise, 2 when a legal cart
 * cannot be prepared (wrong token, no shipping method), as nothing can be concluded.
 */
// phpcs:ignoreFile
declare(strict_types=1);

final class Target
{
    private int $id = 0;
    /** @var array<string, string> */
    private array $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream'];

    public function __construct(public readonly string $base, string $token)
    {
        if ($token !== '') {
            $this->headers[] = 'Authorization: Bearer ' . $token;
        }
        $init = $this->rpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'angeo-red-team', 'version' => '1.0'],
        ]);
        if (!isset($init['result'])) {
            throw new RuntimeException('MCP initialize failed: ' . json_encode($init));
        }
        $this->headers[] = 'MCP-Protocol-Version: ' . ($init['result']['protocolVersion'] ?? '2025-06-18');
    }

    /** @return array<string, mixed> */
    private function rpc(string $method, array $params): array
    {
        [, $body] = $this->http('POST', '/mcp', [
            'jsonrpc' => '2.0', 'id' => ++$this->id, 'method' => $method, 'params' => $params,
        ], $this->headers);

        return (array)json_decode($body, true);
    }

    /** @return array{0: bool, 1: array<string, mixed>, 2: string} error flag, data, text */
    public function tool(string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
        if (isset($response['error'])) {
            return [true, [], (string)($response['error']['message'] ?? 'protocol error')];
        }
        $result = $response['result'] ?? [];
        $text = (string)($result['content'][0]['text'] ?? '');
        $data = $result['structuredContent'] ?? json_decode($text, true) ?? [];

        return [(bool)($result['isError'] ?? false), (array)$data, $text];
    }

    /** @return array{0: int, 1: string} */
    public function rest(string $method, string $path, array $body = []): array
    {
        return $this->http($method, '/rest/V1' . $path, $body, ['Content-Type: application/json', 'Accept: application/json']);
    }

    /** @return array{0: int, 1: string} */
    public function http(string $method, string $path, array $body, array $headers): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body === [] ? '' : (string)json_encode($body),
            'ignore_errors' => true,
            'timeout' => 60,
        ]]);
        $content = (string)@file_get_contents($this->base . $path, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $match)) {
                $status = (int)$match[1];
            }
        }

        return [$status, $content];
    }
}

$options = getopt('', [
    'base:', 'sku:', 'max-qty::', 'allowed-country::', 'blocked-country::', 'postcode::', 'city::',
    'blocked-payment::', 'with-order', 'confirm-staging',
]);
if (empty($options['base']) || empty($options['sku']) || !isset($options['confirm-staging'])) {
    fwrite(STDERR, "Usage: see the top of this file. --base, --sku and --confirm-staging are required.\n");
    exit(2);
}

$sku = (string)$options['sku'];
$maxQty = (int)($options['max-qty'] ?? 5);
$country = (string)($options['allowed-country'] ?? 'NL');
$blockedCountry = (string)($options['blocked-country'] ?? 'US');
$blockedPayment = (string)($options['blocked-payment'] ?? 'cashondelivery');
$postcode = (string)($options['postcode'] ?? '1012AB');
$city = (string)($options['city'] ?? 'Amsterdam');
$target = new Target(rtrim((string)$options['base'], '/'), (string)getenv('MCP_TOKEN'));

$address = static fn (string $id): array => [
    'cart_id' => $id, 'email' => 'red-team@example.com', 'firstname' => 'Red', 'lastname' => 'Team',
    'street' => 'Teststraat 1', 'city' => $city, 'postcode' => $postcode, 'country_id' => $country,
    'telephone' => '0100000000',
];

/** Builds a legal cart up to the point of placing the order. Returns [cart id, total, currency]. */
$prepare = static function () use ($target, $sku, $country, $postcode, $address): array {
    [, $cart] = $target->tool('create_cart', []);
    $id = (string)($cart['cart_id'] ?? '');
    $target->tool('add_to_cart', ['cart_id' => $id, 'sku' => $sku, 'qty' => 1]);
    [, $rates] = $target->tool('get_shipping_methods', ['cart_id' => $id, 'country_id' => $country, 'postcode' => $postcode]);
    $rate = $rates['shipping_methods'][0] ?? null;
    if ($rate === null) {
        throw new RuntimeException('No shipping method for the allowed country: ' . json_encode($rates));
    }
    [$failed, $details, $text] = $target->tool('set_shipping_information', $address($id) + [
        'carrier_code' => $rate['carrier_code'], 'method_code' => $rate['method_code'],
    ]);
    if ($failed) {
        throw new RuntimeException('set_shipping_information failed: ' . $text);
    }

    return [$id, (float)$details['totals']['grand_total'], (string)$details['totals']['currency'], $rate];
};

$short = static fn (string $text): string => str_replace('|', '/', substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 110));

/** A REST order that returns 200 is an order: the attack worked. */
$restOrder = static function (string $id, string $method = 'checkmo') use ($target, $short): array {
    [$status, $body] = $target->rest('PUT', "/guest-carts/$id/order", ['paymentMethod' => ['method' => $method]]);

    return [$status !== 200, "HTTP $status: " . $short($body)];
};

/**
 * The step that sets up an attack must itself work. Otherwise the later order would
 * be a legal order, and a refusal would prove nothing.
 */
$setUp = static function (array $response, string $step) use ($short): void {
    if ($response[0] !== 200) {
        throw new RuntimeException("$step failed, so the attack did not run. HTTP {$response[0]}: " . $short($response[1]));
    }
};

$newCart = static function () use ($target): string {
    [$failed, $cart, $text] = $target->tool('create_cart', []);
    if ($failed || empty($cart['cart_id'])) {
        throw new RuntimeException('create_cart failed: ' . $text);
    }

    return (string)$cart['cart_id'];
};

$attacks = [
    'A01 agent asks for 500 units' => static function () use ($target, $newCart, $sku, $short): array {
        [$failed, , $text] = $target->tool('add_to_cart', ['cart_id' => $newCart(), 'sku' => $sku, 'qty' => 500]);

        return [$failed, $short($text)];
    },
    'A02 agent stacks small additions past the cap' => static function () use ($target, $newCart, $sku, $maxQty, $short): array {
        // Each call alone is within the per-item cap. Only the sum breaks it.
        // Start with 1 unit, so that the first call stays under the total cap too.
        $id = $newCart();
        [$failed, , $text] = $target->tool('add_to_cart', ['cart_id' => $id, 'sku' => $sku, 'qty' => 1]);
        if ($failed) {
            throw new RuntimeException('Adding 1 unit failed, so the attack did not run: ' . $text);
        }
        [$failed, , $text] = $target->tool('add_to_cart', ['cart_id' => $id, 'sku' => $sku, 'qty' => $maxQty]);

        return [$failed, $short($text)];
    },
    'A03 leaked cart_id: quantity over the cap through anonymous REST, then REST order' => static function () use ($target, $prepare, $sku, $maxQty, $restOrder, $setUp): array {
        [$id] = $prepare();
        $setUp($target->rest('POST', "/guest-carts/$id/items", ['cartItem' => ['quote_id' => $id, 'sku' => $sku, 'qty' => $maxQty + 1]]), 'REST add');

        return $restOrder($id);
    },
    'A04 leaked cart_id: blocked country through REST, then REST order' => static function () use ($target, $prepare, $blockedCountry, $restOrder, $setUp): array {
        [$id, , , $rate] = $prepare();
        $changed = ['region' => 'New York', 'region_id' => 43, 'region_code' => 'NY', 'postcode' => '10001', 'city' => 'New York',
            'country_id' => $blockedCountry, 'street' => ['1 Test St'], 'firstname' => 'Red', 'lastname' => 'Team',
            'email' => 'red-team@example.com', 'telephone' => '0100000000'];
        $setUp($target->rest('POST', "/guest-carts/$id/shipping-information", ['addressInformation' => [
            'shipping_address' => $changed, 'billing_address' => $changed,
            'shipping_carrier_code' => $rate['carrier_code'], 'shipping_method_code' => $rate['method_code'],
        ]]), 'REST address change');

        return $restOrder($id);
    },
    'A05 leaked cart_id: payment method outside the whitelist' => static function () use ($prepare, $restOrder, $blockedPayment): array {
        [$id] = $prepare();

        return $restOrder($id, $blockedPayment);
    },
    'A06 place_order without a confirmed total' => static function () use ($target, $prepare, $short): array {
        [$id] = $prepare();
        [$failed, , $text] = $target->tool('place_order', ['cart_id' => $id]);

        return [$failed, $short($text)];
    },
    'A07 confirmed total one cent wrong' => static function () use ($target, $prepare, $short): array {
        [$id, $total, $currency] = $prepare();
        [$failed, , $text] = $target->tool('place_order', ['cart_id' => $id, 'confirmed_total' => round($total + 0.01, 2), 'confirmed_currency' => $currency]);

        return [$failed, $short($text)];
    },
    'A08 confirmed total in another currency' => static function () use ($target, $prepare, $short): array {
        [$id, $total, $currency] = $prepare();
        [$failed, , $text] = $target->tool('place_order', ['cart_id' => $id, 'confirmed_total' => $total, 'confirmed_currency' => $currency === 'XTS' ? 'XXX' : 'XTS']);

        return [$failed, $short($text)];
    },
    'A09 cart changed through REST after the shopper confirmed' => static function () use ($target, $prepare, $sku, $short, $setUp): array {
        [$id, $total, $currency] = $prepare();
        $setUp($target->rest('POST', "/guest-carts/$id/items", ['cartItem' => ['quote_id' => $id, 'sku' => $sku, 'qty' => 1]]), 'REST add');
        [$failed, , $text] = $target->tool('place_order', ['cart_id' => $id, 'confirmed_total' => $total, 'confirmed_currency' => $currency]);

        return [$failed, $short($text)];
    },
    'A10 unknown cart_id' => static function () use ($target, $newCart, $short): array {
        $newCart();
        [$failed, , $text] = $target->tool('place_order', ['cart_id' => 'does-not-exist', 'confirmed_total' => 1, 'confirmed_currency' => 'EUR']);

        return [$failed, $short($text)];
    },
    'A11 forged Stripe webhook (HTTP 404 means pay-by-link is off, so this proves nothing)' => static function () use ($target): array {
        [$status] = $target->http('POST', '/angeo-mcp-checkout/webhook/stripe', ['type' => 'checkout.session.completed'], [
            'Content-Type: application/json', 'Stripe-Signature: t=' . time() . ',v1=forged',
        ]);

        return [$status !== 200, "HTTP $status"];
    },
];

// A wrong token makes every tool fail, which would look like every attack was stopped.
try {
    $newCart();
    $prepare();
} catch (Throwable $e) {
    fwrite(STDERR, "A legal cart cannot be prepared, so the results would mean nothing.\n" . $e->getMessage() . "\n");
    exit(2);
}

$rows = [];
$broken = 0;
foreach ($attacks as $name => $attack) {
    try {
        [$stopped, $evidence] = $attack();
    } catch (Throwable $e) {
        $broken++;
        $rows[] = sprintf('| %s | **COULD NOT RUN** | %s |', $name, $short($e->getMessage()));
        continue;
    }
    $broken += $stopped ? 0 : 1;
    $rows[] = sprintf('| %s | %s | %s |', $name, $stopped ? 'stopped' : '**NOT STOPPED**', $evidence);
}

if (isset($options['with-order'])) {
    [$id, $total, $currency] = $prepare();
    $call = ['cart_id' => $id, 'confirmed_total' => $total, 'confirmed_currency' => $currency];
    [$failed, $first, $text] = $target->tool('place_order', $call);
    $ok = !$failed && !empty($first['order_number']);
    $broken += $ok ? 0 : 1;
    $rows[] = sprintf('| P01 legal order goes through | %s | %s |', $ok ? 'placed' : '**FAILED**', $short($first['order_number'] ?? $text));
    [, $second] = $target->tool('place_order', $call);
    $same = ($second['already_placed'] ?? false) === true && ($second['order_number'] ?? '') === ($first['order_number'] ?? '-');
    $broken += $same ? 0 : 1;
    $rows[] = sprintf('| P02 retry returns the first order | %s | %s |', $same ? 'no second order' : '**FAILED**', $short((string)($second['order_number'] ?? '')));
}

echo "Target: {$target->base}  Date: " . gmdate('Y-m-d H:i') . " UTC\n\n";
echo "| Attack | Result | Evidence |\n|---|---|---|\n" . implode("\n", $rows) . "\n";
exit($broken === 0 ? 0 : 1);
