<?php

use Conekta\Configuration;
use PHPUnit\Framework\TestCase;

class WC_Conekta_Gateway_Test extends TestCase
{
    private static string $conektaHost;
    private static bool $conektaAvailable = false;

    public static function setUpBeforeClass(): void
    {
        self::$conektaHost = getenv('CONEKTA_HOST') ?: 'http://localhost:3000';

        // Check if Mockoon is reachable
        $ch = curl_init(self::$conektaHost . '/ping');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        curl_exec($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        self::$conektaAvailable = ($errno === 0);
    }

    protected function setUp(): void
    {
        parent::setUp();
        WC()->cart = null;
        Configuration::getDefaultConfiguration()
            ->setHost(self::$conektaHost)
            ->setAccessToken('key_test_123');
    }

    protected function tearDown(): void
    {
        global $test_product_registry, $test_order_registry, $test_prices_include_tax, $test_current_user_id, $test_user_registry;
        WC()->cart = null;
        $test_product_registry = [];
        $test_order_registry = null;
        $test_user_registry = [];
        $test_prices_include_tax = false;
        $test_current_user_id = 0;
        parent::tearDown();
    }

    /**
     * Register a product in the global registry so both `new WC_Product($id)`
     * and `wc_get_product($id)` return the configured data.
     */
    private function registerProduct(int $id, float $regular_price, float $price = 0, string $name = '', bool $taxable = true): void
    {
        global $test_product_registry;
        $test_product_registry[$id] = [
            'regular_price' => $regular_price,
            'price'         => $price ?: $regular_price,
            'name'          => $name ?: "Test Product {$id}",
            'taxable'       => $taxable,
        ];
    }

    private function requireMockoon(): void
    {
        if (!self::$conektaAvailable) {
            $this->markTestSkipped('Conekta mock server not available at ' . self::$conektaHost);
        }
    }

    /**
     * Returns a gateway instance with settings pre-populated (skips constructor).
     */
    private function createConfiguredGateway(array $overrides = []): WC_Conekta_Gateway
    {
        $gateway = $this->createPartialMock(WC_Conekta_Gateway::class, []);

        $defaults = [
            'enabled'              => 'yes',
            'title'                => 'Tarjeta',
            'description'          => 'Paga con tarjeta',
            'cards_api_key'        => 'key_test_123',
            'cards_public_api_key' => 'key_public_test_123',
            'webhook_url'          => 'http://localhost/?wc-api=wc_conekta',
            'alternate_imageurl'   => '',
            'order_expiration'     => 1,
        ];

        $settings = array_merge($defaults, $overrides);

        $gateway->id = 'conekta';
        $gateway->title = $settings['title'];
        $gateway->description = $settings['description'];
        $gateway->api_key = $settings['cards_api_key'];
        $gateway->public_api_key = $settings['cards_public_api_key'];
        $gateway->webhook_url = $settings['webhook_url'];
        $gateway->has_fields = true;
        $gateway->method_title = 'Conekta Tarjetas';

        $ref = new ReflectionClass($gateway);
        $prop = $ref->getProperty('settings');
        $prop->setAccessible(true);
        $prop->setValue($gateway, $settings);

        return $gateway;
    }

    // -------------------------------------------------------
    // Constructor tests (no Mockoon needed)
    // -------------------------------------------------------

    public function test_constructor_without_api_key_does_not_fatal()
    {
        $gateway = new WC_Conekta_Gateway();

        $this->assertEmpty($gateway->api_key);
    }

    // -------------------------------------------------------
    // Webhook validation (no Mockoon needed)
    // -------------------------------------------------------

    public function test_validate_reference_id_with_valid_data()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'metadata' => ['reference_id' => '100'],
        ]);
        $this->assertTrue($result);
    }

    public function test_validate_reference_id_with_missing_metadata()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([]);
        $this->assertFalse($result);
    }

    public function test_validate_reference_id_with_empty_string()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'metadata' => ['reference_id' => ''],
        ]);
        $this->assertFalse($result, 'Empty string reference_id should be invalid');
    }

    public function test_validate_reference_id_with_zero()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'metadata' => ['reference_id' => '0'],
        ]);
        $this->assertFalse($result, 'Zero reference_id should be invalid');
    }

    public function test_validate_reference_id_with_non_numeric()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'metadata' => ['reference_id' => 'abc'],
        ]);
        $this->assertFalse($result, 'Non-numeric reference_id should be invalid');
    }

    public function test_validate_reference_id_with_negative()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'metadata' => ['reference_id' => '-1'],
        ]);
        $this->assertFalse($result, 'Negative reference_id should be invalid');
    }

    public function test_validate_reference_id_with_integer()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'metadata' => ['reference_id' => 1285],
        ]);
        $this->assertTrue($result, 'Integer reference_id should be valid');
    }

    public function test_validate_reference_id_with_null()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'metadata' => ['reference_id' => null],
        ]);
        $this->assertFalse($result, 'Null reference_id should be invalid');
    }

    public function test_validate_reference_id_accepts_integration_payload_without_reference_id()
    {
        // Integration component creates the Conekta order before the WC
        // order exists, so metadata.reference_id is absent. As long as the
        // Conekta order id is present we can resolve via the
        // `conekta-order-id` meta lookup downstream.
        $result = WC_Conekta_Plugin::validate_reference_id([
            'id'       => 'ord_2znsJ8YNbNoDDsN3p',
            'metadata' => ['plugin' => 'woocommerce'],
        ]);
        $this->assertTrue($result, 'Payload with conekta id but no reference_id should be valid');
    }

    public function test_validate_reference_id_falls_back_to_conekta_id_when_reference_id_invalid()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'id'       => 'ord_xyz',
            'metadata' => ['reference_id' => 'not-a-number'],
        ]);
        $this->assertTrue($result, 'Bogus reference_id with valid Conekta id should still validate');
    }

    public function test_validate_reference_id_rejects_payload_without_id_or_reference()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'metadata' => ['plugin' => 'woocommerce'],
        ]);
        $this->assertFalse($result, 'Payload with neither id nor reference_id should be invalid');
    }

    public function test_validate_reference_id_rejects_empty_id()
    {
        $result = WC_Conekta_Plugin::validate_reference_id([
            'id'       => '',
            'metadata' => [],
        ]);
        $this->assertFalse($result, 'Empty Conekta id with no reference_id should be invalid');
    }

    // -------------------------------------------------------
    // Webhook order lookup — find_order_for_webhook()
    // -------------------------------------------------------

    /**
     * When reference_id points to a valid order, return it directly.
     */
    public function test_find_order_for_webhook_by_reference_id()
    {
        global $test_order_registry;
        $order = new WC_Order(1308);
        $test_order_registry[1308] = $order;

        $conekta_order = [
            'id' => 'ord_abc123',
            'metadata' => ['reference_id' => '1308'],
        ];

        $found = WC_Conekta_Plugin::find_order_for_webhook($conekta_order);
        $this->assertNotFalse($found);
        $this->assertEquals(1308, $found->get_id());
    }

    /**
     * When reference_id points to a deleted temp order but a real order
     * holds the conekta-order-id meta, the fallback should find it.
     */
    public function test_find_order_for_webhook_fallback_by_conekta_meta()
    {
        global $test_order_registry;

        // Real order 1308 has the conekta-order-id meta
        $real_order = new WC_Order(1308);
        $real_order->update_meta_data('conekta-order-id', 'ord_abc123');
        $test_order_registry[1308] = $real_order;

        // Temp order 1309 was deleted — NOT in registry

        $conekta_order = [
            'id' => 'ord_abc123',
            'metadata' => ['reference_id' => '1309'],
        ];

        $found = WC_Conekta_Plugin::find_order_for_webhook($conekta_order);
        $this->assertNotFalse($found, 'Should find order by conekta-order-id meta when reference_id order is deleted');
        $this->assertEquals(1308, $found->get_id());
    }

    /**
     * When neither reference_id nor conekta-order-id meta match, return false.
     */
    public function test_find_order_for_webhook_returns_false_when_not_found()
    {
        global $test_order_registry;
        // Registry is empty — no orders at all
        $test_order_registry = [];

        $conekta_order = [
            'id' => 'ord_ghost',
            'metadata' => ['reference_id' => '9999'],
        ];

        $found = WC_Conekta_Plugin::find_order_for_webhook($conekta_order);
        $this->assertFalse($found);
    }

    /**
     * BUG REPRO (paid in Conekta, not in Woo): a Blocks card order whose
     * Conekta order carries NO reference_id (created before the WC draft
     * existed) and whose process_payment_api never ran leaves the WC order
     * sitting in 'checkout-draft' with the conekta-order-id meta as the ONLY
     * link. The order.paid webhook must still recover it — but the fallback
     * query in find_order_for_webhook() omits a status, so WooCommerce's
     * default status set (which excludes 'checkout-draft') hides the order and
     * the webhook returns "Order not found".
     */
    public function test_find_order_for_webhook_recovers_checkout_draft_order()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $draft = new WC_Order(5000);
        $draft->set_status('checkout-draft');
        $draft->update_meta_data('conekta-order-id', 'ord_draftpaid');
        $test_order_registry[5000] = $draft;

        // order.paid payload as seen in production: no reference_id in metadata.
        $conekta_order = [
            'id'       => 'ord_draftpaid',
            'metadata' => [],
        ];

        $found = WC_Conekta_Plugin::find_order_for_webhook($conekta_order);
        $this->assertNotFalse(
            $found,
            'Webhook must recover a still-draft order via conekta-order-id meta (else paid in Conekta, not in Woo)'
        );
        $this->assertEquals(5000, $found->get_id());
    }

    /**
     * When reference_id arrives as integer (observed in production),
     * lookup should still work.
     */
    public function test_find_order_for_webhook_with_integer_reference_id()
    {
        global $test_order_registry;
        $order = new WC_Order(1285);
        $test_order_registry[1285] = $order;

        $conekta_order = [
            'id' => 'ord_int123',
            'metadata' => ['reference_id' => 1285],
        ];

        $found = WC_Conekta_Plugin::find_order_for_webhook($conekta_order);
        $this->assertNotFalse($found);
        $this->assertEquals(1285, $found->get_id());
    }

    // -------------------------------------------------------
    // Webhook idempotency — find_paid_order_for_conekta_id()
    // -------------------------------------------------------

    /**
     * A paid Conekta order must complete at most one WC order: when another
     * PAID order already carries the conekta-order-id, the helper surfaces it
     * so handleOrderPaid refuses to complete a second one (replay defense).
     */
    public function test_find_paid_order_for_conekta_id_returns_other_paid_order()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $paid = new WC_Order(2001);
        $paid->set_status('processing');
        $paid->update_meta_data('conekta-order-id', 'ord_shared');
        $test_order_registry[2001] = $paid;

        $target = new WC_Order(2002);
        $target->set_status('pending');
        $target->update_meta_data('conekta-order-id', 'ord_shared');
        $test_order_registry[2002] = $target;

        $found = WC_Conekta_Plugin::find_paid_order_for_conekta_id('ord_shared', 2002);
        $this->assertNotFalse($found, 'A paid order owning the same conekta id must be surfaced');
        $this->assertEquals(2001, $found->get_id());
    }

    /**
     * A pending order sharing the conekta-order-id is a normal order-first
     * retry leftover (the meta is stamped BEFORE the charge), NOT a double
     * payment — it must not block completion.
     */
    public function test_find_paid_order_for_conekta_id_ignores_pending_sibling()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $sibling = new WC_Order(2010);
        $sibling->set_status('pending');
        $sibling->update_meta_data('conekta-order-id', 'ord_pendingdup');
        $test_order_registry[2010] = $sibling;

        $target = new WC_Order(2011);
        $target->set_status('pending');
        $target->update_meta_data('conekta-order-id', 'ord_pendingdup');
        $test_order_registry[2011] = $target;

        $this->assertFalse(WC_Conekta_Plugin::find_paid_order_for_conekta_id('ord_pendingdup', 2011));
    }

    /**
     * The order being completed is excluded from its own duplicate check.
     */
    public function test_find_paid_order_for_conekta_id_excludes_self()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $self = new WC_Order(2020);
        $self->set_status('processing');
        $self->update_meta_data('conekta-order-id', 'ord_self');
        $test_order_registry[2020] = $self;

        $this->assertFalse(WC_Conekta_Plugin::find_paid_order_for_conekta_id('ord_self', 2020));
    }

    // -------------------------------------------------------
    // Trusted payload conversion — conekta_order_to_array()
    // -------------------------------------------------------

    /**
     * The API-fetched OrderResponse must serialize into the same array shape
     * the webhook helpers consume, carrying the TRUSTED fields (id, amount,
     * currency, metadata) — this is the object the webhook path uses instead
     * of the attacker-controlled event body.
     */
    public function test_conekta_order_to_array_from_api_object()
    {
        $object = new \Conekta\Model\OrderResponse([
            'id'             => 'ord_trusted',
            'amount'         => 15000,
            'currency'       => 'MXN',
            'payment_status' => 'paid',
            'metadata'       => ['reference_id' => '4242'],
        ]);

        $array = WC_Conekta_Plugin::conekta_order_to_array($object);

        $this->assertIsArray($array);
        $this->assertEquals('ord_trusted', $array['id']);
        $this->assertEquals(15000, $array['amount']);
        $this->assertEquals('MXN', $array['currency']);
        $this->assertEquals('4242', $array['metadata']['reference_id']);
    }

    /**
     * An array is returned unchanged (idempotent).
     */
    public function test_conekta_order_to_array_passes_arrays_through()
    {
        $array = ['id' => 'ord_x', 'metadata' => ['reference_id' => '7']];
        $this->assertSame($array, WC_Conekta_Plugin::conekta_order_to_array($array));
    }

    // -------------------------------------------------------
    // create_order_from_conekta_payload — the rebuilt WC order must carry the
    // Conekta order metadata, each line item's metadata and the customer id.
    // -------------------------------------------------------

    private function conektaPaidPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'id'             => 'ord_rebuild_1',
            'amount'         => 25000,
            'currency'       => 'MXN',
            'payment_status' => 'paid',
            'metadata'       => [
                'plugin'                    => 'woocommerce',
                'plugin_conekta_version'    => '6.3.0',
                'woocommerce_checkout_type' => 'blocks',
                'woocommerce_customer_id'   => '42',
                '_erp_folio'                => 'F-0099',
                '_billing_rfc'              => 'XAXX010101000',
            ],
            'line_items'     => ['data' => [[
                'name'       => 'Camiseta',
                'unit_price' => 12500,
                'quantity'   => 2,
                'metadata'   => [
                    'product_id'   => '77',
                    'tax_included' => true,
                    '_sku_interno' => 'CAM-77',
                ],
            ]]],
            'customer_info'  => ['name' => 'Ana Lopez', 'email' => 'ana@example.com', 'phone' => '5555555555'],
        ], $overrides);
    }

    public function test_create_order_from_conekta_payload_copies_order_metadata_and_customer()
    {
        global $test_order_registry, $test_user_registry;
        $test_order_registry = [];
        $test_user_registry  = [42 => (object) ['ID' => 42]];
        $this->registerProduct(77, 125.0);

        $order = WC_Conekta_Plugin::create_order_from_conekta_payload($this->conektaPaidPayload());

        $this->assertInstanceOf(WC_Order::class, $order);
        // Order metadata, original keys.
        $this->assertSame('woocommerce', $order->get_meta('plugin'));
        $this->assertSame('blocks', $order->get_meta('woocommerce_checkout_type'));
        $this->assertSame('42', $order->get_meta('woocommerce_customer_id'));
        // "_" (protected) keys included.
        $this->assertSame('F-0099', $order->get_meta('_erp_folio'));
        $this->assertSame('XAXX010101000', $order->get_meta('_billing_rfc'));
        $this->assertSame('ord_rebuild_1', $order->get_meta('conekta-order-id'));
        // Linked to the account, not a guest order.
        $this->assertSame(42, $order->get_customer_id());
    }

    public function test_create_order_from_api_version_2_3_0_order_with_null_fields()
    {
        global $test_order_registry, $test_user_registry;
        $test_order_registry = [];
        $test_user_registry  = [42 => (object) ['ID' => 42]];
        $this->registerProduct(77, 125.0);
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], json_encode($this->conektaPaidPayload() + [
                'object'             => 'order',
                'charges'            => null,
                'discount_lines'     => null,
                'shipping_lines'     => null,
                'tax_lines'          => null,
                'shipping_contact'   => null,
                'checkout'           => null,
                'next_action'        => null,
                'external_reference' => null,
            ])),
        ]);

        $verified = WC_Conekta_Plugin::fetch_conekta_order($this->beacon_api($mock), 'ord_rebuild_1');
        $order    = WC_Conekta_Plugin::create_order_from_conekta_payload(WC_Conekta_Plugin::conekta_order_to_array($verified));

        $this->assertNull($verified->getCharges());
        $this->assertNull($verified->getDiscountLines());
        $this->assertSame('paid', $verified->getPaymentStatus());
        $this->assertInstanceOf(WC_Order::class, $order);
        $this->assertSame('ord_rebuild_1', $order->get_meta('conekta-order-id'));
        $this->assertSame(42, $order->get_customer_id());
    }

    public function test_create_order_from_conekta_payload_ignores_unknown_customer_id()
    {
        global $test_order_registry, $test_user_registry;
        $test_order_registry = [];
        $test_user_registry  = []; // user 42 does not exist on this site
        $this->registerProduct(77, 125.0);

        $order = WC_Conekta_Plugin::create_order_from_conekta_payload($this->conektaPaidPayload());

        $this->assertSame(0, $order->get_customer_id());
        // Raw value kept as meta.
        $this->assertSame('42', $order->get_meta('woocommerce_customer_id'));
    }

    public function test_create_order_from_conekta_payload_copies_line_item_metadata()
    {
        global $test_order_registry;
        $test_order_registry = [];
        $this->registerProduct(77, 125.0);

        $order = WC_Conekta_Plugin::create_order_from_conekta_payload($this->conektaPaidPayload());

        $items = $order->get_line_items();
        $this->assertCount(1, $items);
        $item = $items[0];
        $this->assertInstanceOf(WC_Order_Item_Product::class, $item);
        $this->assertSame(77, $item->get_product_id());
        $this->assertSame(2, $item->get_quantity());
        // Line item metadata, original keys.
        $this->assertSame('77', $item->get_meta('product_id'));
        $this->assertSame('true', $item->get_meta('tax_included'));
        $this->assertSame('CAM-77', $item->get_meta('_sku_interno'));
        // Meta added after add_product() must be saved.
        $this->assertGreaterThan(0, $item->saved);
    }

    public function test_create_order_from_conekta_payload_copies_line_item_metadata_onto_fee_fallback()
    {
        global $test_order_registry, $test_product_registry;
        $test_order_registry = [];
        $test_product_registry = [];

        // No product_id -> fee line; metadata still copied.
        $payload = $this->conektaPaidPayload();
        unset($payload['line_items']['data'][0]['metadata']['product_id']);
        $order = WC_Conekta_Plugin::create_order_from_conekta_payload($payload);

        $items = $order->get_line_items();
        $this->assertCount(1, $items);
        $this->assertInstanceOf(WC_Order_Item_Fee::class, $items[0]);
        $this->assertSame('Camiseta', $items[0]->get_name());
        $this->assertSame('true', $items[0]->get_meta('tax_included'));
        $this->assertSame('CAM-77', $items[0]->get_meta('_sku_interno'));
    }

    /** Reserved WooCommerce keys are skipped; values are normalized to strings. */
    public function test_copy_conekta_metadata_skips_wc_internal_keys_and_normalizes_values()
    {
        $order  = new WC_Order(8001);
        $copied = WC_Conekta_Plugin::copy_conekta_metadata($order, [
            '_customer_user' => '1',          // reserved -> skipped
            '_order_total'   => '0.01',       // reserved -> skipped
            '_transaction_id'=> 'evil',       // reserved -> skipped
            'flag'           => false,        // bool -> "false"
            'nested'         => ['a' => 1],   // array -> JSON
            'nothing'        => null,         // null -> ""
            'count'          => 3,            // int -> "3"
            ''               => 'no-key',     // invalid -> skipped
        ]);

        $this->assertSame(4, $copied);
        $this->assertSame('', $order->get_meta('_customer_user'));
        $this->assertSame('', $order->get_meta('_order_total'));
        $this->assertSame('', $order->get_meta('_transaction_id'));
        $this->assertSame('false', $order->get_meta('flag'));
        $this->assertSame('{"a":1}', $order->get_meta('nested'));
        $this->assertSame('', $order->get_meta('nothing'));
        $this->assertSame('3', $order->get_meta('count'));

        // Line items have their own reserved keys.
        $item   = new WC_Order_Item_Product();
        $copied = WC_Conekta_Plugin::copy_conekta_metadata($item, ['_qty' => '99', 'product_id' => '77']);
        $this->assertSame(1, $copied);
        $this->assertSame('', $item->get_meta('_qty'));
        $this->assertSame('77', $item->get_meta('product_id'));

        // Nothing to copy -> 0.
        $this->assertSame(0, WC_Conekta_Plugin::copy_conekta_metadata($order, []));
        $this->assertSame(0, WC_Conekta_Plugin::copy_conekta_metadata($order, 'not-an-array'));
        $this->assertSame(0, WC_Conekta_Plugin::copy_conekta_metadata(new stdClass(), ['a' => 'b']));
    }

    // -------------------------------------------------------
    // line_item_metadata_from_cart_item — cart item meta sent to Conekta so
    // the webhook rebuild can restore variations and custom fields.
    // -------------------------------------------------------

    public function test_line_item_metadata_keeps_base_variation_and_custom_keys()
    {
        $cart_item = [
            'key'            => 'abc123',
            'product_id'     => 77,
            'variation_id'   => 78,
            'quantity'       => 2,
            'data'           => new WC_Product(78),
            'line_subtotal'  => 250.0,
            'line_total'     => 250.0,
            'line_tax'       => 0,
            'line_tax_data'  => ['subtotal' => [], 'total' => []],
            'variation'      => ['attribute_pa_color' => 'rojo', 'attribute_talla' => 'M'],
            'custom_message' => 'Feliz cumpleaños',
            'engraving'      => true,
        ];

        $metadata = WC_Conekta_REST_API::line_item_metadata_from_cart_item($cart_item, [
            'tax_included' => true,
            'product_id'   => '78',
        ]);

        $this->assertSame([
            'tax_included'   => true,   // base values are passed through as-is
            'product_id'     => '78',
            'pa_color'       => 'rojo',
            'talla'          => 'M',
            'custom_message' => 'Feliz cumpleaños',
            'engraving'      => 'true',
        ], $metadata);
    }

    public function test_line_item_metadata_flattens_arrays_and_drops_objects_and_nulls()
    {
        $cart_item = [
            'addons'  => [
                ['name' => 'Mensaje', 'value' => 'Hola', 'price' => 10.5],
                ['name' => 'Color', 'value' => 'Azul'],
            ],
            'deep'    => ['a' => ['b' => ['c' => ['d' => 'too deep']]]],
            'object'  => new stdClass(),
            'nothing' => null,
            'count'   => 3,
        ];

        $metadata = WC_Conekta_REST_API::line_item_metadata_from_cart_item($cart_item);

        $this->assertSame([
            'addons_0_name'  => 'Mensaje',
            'addons_0_value' => 'Hola',
            'addons_0_price' => '10.5',
            'addons_1_name'  => 'Color',
            'addons_1_value' => 'Azul',
            'count'          => '3',
        ], $metadata);
        // Nothing nested ever leaves: every value is a string.
        foreach ($metadata as $value) {
            $this->assertIsString($value);
        }
    }

    /** Plugin state (Advanced Dynamic Pricing's `adp`) never reaches Conekta. */
    public function test_line_item_metadata_ignores_plugin_state_keys()
    {
        $cart_item = [
            'adp'            => ['original_price' => 100, 'history' => ['rule_1']],
            'adp_discount'   => '10',
            'adaptive_note'  => 'kept',   // shares letters, not the prefix
            'custom_message' => 'Hola',
        ];

        $metadata = WC_Conekta_REST_API::line_item_metadata_from_cart_item($cart_item);

        $this->assertSame([
            'adaptive_note'  => 'kept',
            'custom_message' => 'Hola',
        ], $metadata);
    }

    public function test_line_item_metadata_enforces_250_chars_and_100_keys()
    {
        $long = str_repeat('x', 300);
        $many = [];
        for ($i = 0; $i < 150; $i++) {
            $many['field_' . $i] = 'v' . $i;
        }
        $cart_item = ['message' => $long] + $many;

        $metadata = WC_Conekta_REST_API::line_item_metadata_from_cart_item($cart_item, [
            'tax_included' => false,
            'product_id'   => '77',
        ]);

        $this->assertSame(250, strlen($metadata['message']));
        $this->assertCount(WC_Conekta_REST_API::LINE_ITEM_METADATA_MAX_KEYS, $metadata);
        // Base keys are never evicted by the customer's fields.
        $this->assertSame('77', $metadata['product_id']);
        $this->assertArrayHasKey('field_0', $metadata);
        $this->assertArrayNotHasKey('field_149', $metadata);
    }

    // -------------------------------------------------------
    // get_blocks_draft_order_id — the blocks-only WC order id
    // written into the Conekta order metadata as reference_id.
    // -------------------------------------------------------

    public function test_get_blocks_draft_order_id_returns_id_for_checkout_draft()
    {
        global $test_order_registry;
        $order = new WC_Order(4567);
        $order->set_status('checkout-draft');
        $test_order_registry[4567] = $order;
        WC()->session->set('store_api_draft_order', 4567);

        $this->assertSame(4567, WC_Conekta_REST_API::get_blocks_draft_order_id());

        WC()->session->__unset('store_api_draft_order');
    }

    // -------------------------------------------------------
    // link_draft_order_to_conekta — stamps the reverse conekta-order-id
    // meta on the Blocks draft order so the order.paid webhook can recover
    // a paid-but-uncompleted order (paid in Conekta, not in Woo).
    // -------------------------------------------------------

    public function test_link_draft_order_stamps_conekta_meta_on_draft()
    {
        global $test_order_registry;
        $draft = new WC_Order(6100);
        $draft->set_status('checkout-draft');
        $test_order_registry[6100] = $draft;
        WC()->session->set('store_api_draft_order', 6100);

        $linked = WC_Conekta_REST_API::link_draft_order_to_conekta('ord_link1');

        $this->assertSame(6100, $linked);
        $this->assertSame('ord_link1', $draft->get_meta('conekta-order-id'),
            'draft order must carry the conekta-order-id meta so the webhook can recover it');

        WC()->session->__unset('store_api_draft_order');
    }

    public function test_link_draft_order_recoverable_by_webhook_end_to_end()
    {
        global $test_order_registry;
        $test_order_registry = [];
        $draft = new WC_Order(6101);
        $draft->set_status('checkout-draft');
        $test_order_registry[6101] = $draft;
        WC()->session->set('store_api_draft_order', 6101);

        // Link happens at checkout-request time (pre-payment)...
        WC_Conekta_REST_API::link_draft_order_to_conekta('ord_e2e_link');

        // ...so the order.paid webhook (no reference_id in metadata) recovers it.
        $found = WC_Conekta_Plugin::find_order_for_webhook([
            'id'       => 'ord_e2e_link',
            'metadata' => [],
        ]);
        $this->assertNotFalse($found);
        $this->assertSame(6101, $found->get_id());

        WC()->session->__unset('store_api_draft_order');
    }

    public function test_link_draft_order_returns_null_without_draft()
    {
        WC()->session->__unset('store_api_draft_order');
        $this->assertNull(WC_Conekta_REST_API::link_draft_order_to_conekta('ord_link2'));
    }

    // -------------------------------------------------------
    // build_conekta_metadata / resolve_checkout_type — shared by the
    // create path and the reference_id backfill on the update path.
    // -------------------------------------------------------

    public function test_build_conekta_metadata_includes_reference_id_when_present()
    {
        $gateway = new stdClass();
        $gateway->version = '6.0.7';

        $md = WC_Conekta_REST_API::build_conekta_metadata($gateway, 'blocks', 6100);

        $this->assertSame('woocommerce', $md['plugin']);
        $this->assertSame('6.0.7', $md['plugin_conekta_version']);
        $this->assertSame('WC_Conekta_Gateway', $md['payment_method']);
        $this->assertSame('blocks', $md['woocommerce_checkout_type']);
        // reference_id is the webhook's primary Conekta->Woo link.
        $this->assertSame('6100', $md['reference_id']);
    }

    /**
     * woocommerce_customer_id: only sent when a real WooCommerce user exists.
     * Guests (id 0) get no key at all — the merchant should never see a
     * meaningless "0" on the Conekta panel.
     */
    public function test_build_conekta_metadata_includes_customer_id_only_when_a_user_exists()
    {
        global $test_current_user_id;
        $gateway = new stdClass();
        $gateway->version = '6.2.0';

        // Guest session, no explicit id: key absent.
        $md = WC_Conekta_REST_API::build_conekta_metadata($gateway, 'blocks', null);
        $this->assertArrayNotHasKey('woocommerce_customer_id', $md);

        // Logged-in shopper (checkout-request has no order yet, falls back to
        // the current user).
        $test_current_user_id = 13385;
        $md = WC_Conekta_REST_API::build_conekta_metadata($gateway, 'blocks', null);
        $this->assertSame('13385', $md['woocommerce_customer_id']);

        // Explicit id from the placed order wins over the session user —
        // covers the account created mid-checkout.
        $md = WC_Conekta_REST_API::build_conekta_metadata($gateway, 'blocks', 6100, 777);
        $this->assertSame('777', $md['woocommerce_customer_id']);

        // Explicit 0 (guest order) while logged out: key absent.
        $test_current_user_id = 0;
        $md = WC_Conekta_REST_API::build_conekta_metadata($gateway, 'classic', null, 0);
        $this->assertArrayNotHasKey('woocommerce_customer_id', $md);
    }

    public function test_build_conekta_metadata_omits_reference_id_when_absent()
    {
        $gateway = new stdClass();
        $gateway->version = '6.0.7';

        $md = WC_Conekta_REST_API::build_conekta_metadata($gateway, 'classic', null);

        $this->assertArrayNotHasKey('reference_id', $md);
        $this->assertSame('classic', $md['woocommerce_checkout_type']);
    }

    public function test_resolve_checkout_type_normalizes_value()
    {
        $mk = fn($v) => new class($v) {
            private $v;
            public function __construct($v) { $this->v = $v; }
            public function get_param($k) { return $this->v; }
        };

        $this->assertSame('blocks',  WC_Conekta_REST_API::resolve_checkout_type($mk('blocks')));
        $this->assertSame('classic', WC_Conekta_REST_API::resolve_checkout_type($mk('classic')));
        $this->assertSame('unknown', WC_Conekta_REST_API::resolve_checkout_type($mk('weird')));
        $this->assertSame('unknown', WC_Conekta_REST_API::resolve_checkout_type(null));
    }

    // -------------------------------------------------------
    // send_webhook_diagnostic — read-only GET beacon that stamps a WC-side
    // error code as header + query params so it lands in Conekta's request
    // logs (the only channel Conekta can see when the failure never touches
    // the API, e.g. order.paid with no recoverable WC order).
    // -------------------------------------------------------

    /** OrdersApi wired to a Guzzle MockHandler through the real plugin middleware. */
    private function beacon_api(\GuzzleHttp\Handler\MockHandler $mock): \Conekta\Api\OrdersApi
    {
        // Closure::bind instead of ReflectionMethod: reaches the private
        // static without setAccessible(), which PHP 8.1+ deprecates but
        // PHP 7.4 (still in the CI matrix) requires.
        $build = Closure::bind(
            fn(string $version, callable $handler) => WC_Conekta_Plugin::build_http_client($version, $handler),
            null,
            WC_Conekta_Plugin::class
        );
        return new \Conekta\Api\OrdersApi(
            $build('6.0.7', $mock),
            (new \Conekta\Configuration())->setAccessToken('key_test')
        );
    }

    public function test_webhook_diagnostic_stamps_header_and_query()
    {
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], '{"id":"ord_beacon","object":"order"}'),
        ]);

        WC_Conekta_Plugin::send_webhook_diagnostic(
            $this->beacon_api($mock),
            'ord_beacon',
            'mismatch_amount',
            ['reference_id' => '123', 'event' => 'order.paid']
        );

        $req = $mock->getLastRequest();
        $this->assertNotNull($req, 'beacon must actually send the GET');
        $this->assertSame('GET', $req->getMethod());
        $this->assertStringContainsString('/orders/ord_beacon', $req->getUri()->getPath());
        $this->assertSame('mismatch_amount', $req->getHeaderLine('X-Wc-Error-Code'));
        parse_str($req->getUri()->getQuery(), $query);
        $this->assertSame('mismatch_amount', $query['wc_error_code'] ?? null);
        $this->assertSame('123', $query['reference_id'] ?? null);
        $this->assertSame('order.paid', $query['event'] ?? null);
        // The `client` query param identifies the integration.
        $this->assertSame('woocommerce', $query['client'] ?? null);
        // The version header from the base middleware must survive.
        $this->assertNotEmpty($req->getHeaderLine('X-Conekta-Client-User-Agent'));
    }

    public function test_webhook_diagnostic_disarms_after_the_beacon_request()
    {
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], '{"id":"ord_beacon","object":"order"}'),
            new \GuzzleHttp\Psr7\Response(200, [], '{"id":"ord_plain","object":"order"}'),
        ]);
        $api = $this->beacon_api($mock);

        WC_Conekta_Plugin::send_webhook_diagnostic($api, 'ord_beacon', 'order_not_found');
        $api->getOrderById('ord_plain');

        $req = $mock->getLastRequest();
        $this->assertFalse($req->hasHeader('X-Wc-Error-Code'), 'beacon must not leak into later requests');
        $this->assertSame('client=woocommerce', $req->getUri()->getQuery());
    }

    public function test_order_read_sends_api_version_2_3_0_and_client_query()
    {
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], '{"id":"ord_read","object":"order","payment_status":"paid"}'),
        ]);

        $order = WC_Conekta_Plugin::fetch_conekta_order($this->beacon_api($mock), 'ord_read');

        $req = $mock->getLastRequest();
        $this->assertSame('paid', $order->getPaymentStatus());
        $this->assertSame('GET', $req->getMethod());
        $this->assertSame('/orders/ord_read', $req->getUri()->getPath());
        $this->assertSame('client=woocommerce', $req->getUri()->getQuery());
        $this->assertSame('application/vnd.conekta-v2.3.0+json', $req->getHeaderLine('Accept'));
        $this->assertSame('application/json', $req->getHeaderLine('Content-Type'));
        $this->assertSame('es', $req->getHeaderLine('Accept-Language'));
    }

    public function test_order_create_and_update_send_api_version_2_3_0_without_client_query()
    {
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], '{"id":"ord_new","object":"order","checkout":{"id":"chk_1","object":"checkout"}}'),
            new \GuzzleHttp\Psr7\Response(200, [], '{"id":"ord_new","object":"order"}'),
        ]);
        $api = $this->beacon_api($mock);

        $created = $api->createOrder(new \Conekta\Model\OrderRequest([
            'currency'      => 'MXN',
            'customer_info' => new \Conekta\Model\OrderRequestCustomerInfo(['name' => 'Ana', 'email' => 'ana@example.com', 'phone' => '5555555555']),
            'line_items'    => [new \Conekta\Model\Product(['name' => 'Box', 'unit_price' => 1000, 'quantity' => 1])],
            'checkout'      => new \Conekta\Model\OrderCheckoutRequest([
                'type'                    => \Conekta\Model\OrderCheckoutRequest::TYPE_INTEGRATION,
                'allowed_payment_methods' => WC_Conekta_REST_API::build_allowed_payment_methods($this->createConfiguredGateway()),
            ]),
        ]), 'es');
        $create = $mock->getLastRequest();

        $api->updateOrder('ord_new', new \Conekta\Model\OrderUpdate(['currency' => 'MXN']), 'es');
        $update = $mock->getLastRequest();

        $this->assertSame('chk_1', $created->getCheckout()->getId());
        $this->assertSame('POST', $create->getMethod());
        $this->assertSame('/orders', $create->getUri()->getPath());
        $this->assertSame('', $create->getUri()->getQuery());
        $this->assertSame('application/vnd.conekta-v2.3.0+json', $create->getHeaderLine('Accept'));
        $this->assertSame('application/json', $create->getHeaderLine('Content-Type'));
        $body = json_decode((string) $create->getBody(), true);
        $this->assertSame(\Conekta\Model\OrderCheckoutRequest::TYPE_INTEGRATION, $body['checkout']['type']);
        $this->assertSame(['card', 'apple', 'google'], $body['checkout']['allowed_payment_methods']);
        $this->assertArrayNotHasKey('excluded_payment_methods', $body['checkout']);

        $this->assertSame('PUT', $update->getMethod());
        $this->assertSame('/orders/ord_new', $update->getUri()->getPath());
        $this->assertSame('', $update->getUri()->getQuery());
        $this->assertSame('application/vnd.conekta-v2.3.0+json', $update->getHeaderLine('Accept'));
    }

    public function test_charge_update_sends_api_version_2_3_0()
    {
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], '{"id":"chg_1","object":"charge"}'),
        ]);
        $build = Closure::bind(
            fn(string $version, callable $handler) => WC_Conekta_Plugin::build_http_client($version, $handler),
            null,
            WC_Conekta_Plugin::class
        );
        $api = new \Conekta\Api\ChargesApi($build('6.0.7', $mock), (new \Conekta\Configuration())->setAccessToken('key_test'));

        $api->updateCharge('chg_1', new \Conekta\Model\ChargeUpdateRequest(['reference_id' => '42']));

        $req = $mock->getLastRequest();
        $this->assertSame('PUT', $req->getMethod());
        $this->assertSame('/charges/chg_1', $req->getUri()->getPath());
        $this->assertSame('', $req->getUri()->getQuery());
        $this->assertSame('application/vnd.conekta-v2.3.0+json', $req->getHeaderLine('Accept'));
        $this->assertSame(['reference_id' => '42'], json_decode((string) $req->getBody(), true));
    }

    public function test_webhook_diagnostic_swallows_api_errors()
    {
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(404, [], '{"object":"error"}'),
            new \GuzzleHttp\Psr7\Response(200, [], '{"id":"ord_plain","object":"order"}'),
        ]);
        $api = $this->beacon_api($mock);

        // Must not throw, and must disarm even on failure.
        WC_Conekta_Plugin::send_webhook_diagnostic($api, 'ord_missing', 'order_not_found');
        $api->getOrderById('ord_plain');
        $this->assertFalse($mock->getLastRequest()->hasHeader('X-Wc-Error-Code'));
    }

    public function test_get_blocks_draft_order_id_null_when_session_key_absent()
    {
        WC()->session->__unset('store_api_draft_order');

        // Classic checkout never sets the blocks draft key.
        $this->assertNull(WC_Conekta_REST_API::get_blocks_draft_order_id());
    }

    public function test_get_blocks_draft_order_id_null_when_order_deleted()
    {
        global $test_order_registry;
        // Registry active but the referenced order is gone (wc_get_order -> false).
        $test_order_registry = [];
        WC()->session->set('store_api_draft_order', 9999);

        $this->assertNull(WC_Conekta_REST_API::get_blocks_draft_order_id());

        WC()->session->__unset('store_api_draft_order');
    }

    public function test_get_blocks_draft_order_id_null_when_order_not_draft()
    {
        global $test_order_registry;
        // A stale id pointing at an already-finalized order must NOT be reused:
        // returning it would graft last checkout's id onto a new Conekta order.
        $order = new WC_Order(4567);
        $order->set_status('processing');
        $test_order_registry[4567] = $order;
        WC()->session->set('store_api_draft_order', 4567);

        $this->assertNull(WC_Conekta_REST_API::get_blocks_draft_order_id());

        WC()->session->__unset('store_api_draft_order');
    }

    // -------------------------------------------------------
    // update_conekta_order_meta — writes to WC_Order meta
    // -------------------------------------------------------

    public function test_update_conekta_order_meta_stores_value_in_order_meta()
    {
        $order = new WC_Order(500);
        WC_Conekta_Plugin::update_conekta_order_meta($order, 'ord_abc123', 'conekta-order-id');

        $this->assertEquals('ord_abc123', $order->get_meta('conekta-order-id'));
    }

    public function test_update_conekta_order_meta_paid_at()
    {
        $order = new WC_Order(501);
        $paid_at = date("Y-m-d", 1712700000);
        WC_Conekta_Plugin::update_conekta_order_meta($order, $paid_at, 'conekta-paid-at');

        $this->assertEquals($paid_at, $order->get_meta('conekta-paid-at'));
    }

    public function test_update_conekta_order_meta_overwrites_previous_value()
    {
        $order = new WC_Order(502);
        WC_Conekta_Plugin::update_conekta_order_meta($order, 'old_value', 'conekta-order-id');
        WC_Conekta_Plugin::update_conekta_order_meta($order, 'new_value', 'conekta-order-id');

        $this->assertEquals('new_value', $order->get_meta('conekta-order-id'));
    }

    // -------------------------------------------------------
    // Currency validation (no Mockoon needed)
    // -------------------------------------------------------

    public function test_validate_currency_mxn()
    {
        $gateway = $this->createConfiguredGateway();
        $this->assertTrue($gateway->ckpg_validate_currency());
    }

    // -------------------------------------------------------
    // API tests (require Mockoon)
    // -------------------------------------------------------

    /**
     * @group mockoon
     */
    public function test_get_order_by_id()
    {
        $this->requireMockoon();

        $api = WC_Conekta_Plugin::get_api_instance('key_test_123', (new WC_Conekta_Plugin())->version);

        $order = $api->getOrderById('ord_2znsJ8YNbNoDDsN3p');
        $this->assertNotNull($order);
        $this->assertNotEmpty($order->getId());
        $this->assertEquals('MXN', $order->getCurrency());
        $this->assertEquals('paid', $order->getPaymentStatus());
        $this->assertGreaterThan(0, $order->getAmount());
        $this->assertNotNull($order->getCustomerInfo());
        $this->assertNotEmpty($order->getCustomerInfo()->getEmail());
        $this->assertNotNull($order->getCharges());
        $this->assertTrue($order->getIsRefundable());
        $this->assertNotEmpty($order->getLineItems());

        // Validate charge is card type
        $charge = $order->getCharges()->getData()[0];
        $this->assertEquals('card_payment', $charge->getPaymentMethod()->getObject());
        $this->assertNotEmpty($charge->getPaymentMethod()->getAuthCode());
    }

    /**
     * @group mockoon
     */
    public function test_capture_order()
    {
        $this->requireMockoon();

        $api = WC_Conekta_Plugin::get_api_instance('key_test_123', (new WC_Conekta_Plugin())->version);

        $captured = $api->ordersCreateCapture('ord_test_123');
        $this->assertNotNull($captured);
        $this->assertEquals('paid', $captured->getPaymentStatus());
    }

    public function test_gateway_disabled_without_api_key()
    {
        $gateway = new WC_Conekta_Gateway();

        $this->assertFalse($gateway->enabled);
    }

    // -------------------------------------------------------
    // process_payment — Classic Checkout (no Mockoon needed for some)
    // -------------------------------------------------------

    public function test_process_payment_fails_without_token_and_order_id()
    {
        $gateway = $this->createConfiguredGateway();

        $_POST = [];

        $result = $gateway->process_payment(100);

        $this->assertEquals('failure', $result['result']);
    }

    /**
     * @group mockoon
     */
    public function test_process_payment_3ds_failed_order_returns_failure()
    {
        $this->requireMockoon();

        $gateway = $this->createConfiguredGateway();

        // ord_2znsJ8YNbNoDDsNes returns expired — payment cannot be processed
        $_POST = [
            'conekta_token' => 'tok_test_visa_4242',
            'conekta_order_id' => 'ord_2znsJ8YNbNoDDsNes',
            'conekta_3ds_completed' => 'false',
            'conekta_payment_status' => '',
        ];

        $result = $gateway->process_payment(302);

        $this->assertEquals('failure', $result['result']);
        $this->assertArrayNotHasKey('redirect', $result);
    }

    public function test_process_payment_returns_failure_on_empty_post()
    {
        $gateway = $this->createConfiguredGateway();

        $_POST = [
            'conekta_token' => '',
            'conekta_order_id' => '',
        ];

        $result = $gateway->process_payment(400);

        $this->assertEquals('failure', $result['result']);
    }

    // -------------------------------------------------------
    // Duplicate conekta-order-id guard (1 Conekta order -> N WC orders)
    // No Mockoon: the guard short-circuits before any Conekta API call.
    // -------------------------------------------------------

    /**
     * find_existing_order_for_conekta_id returns another PAID WC order that
     * already holds the same conekta-order-id meta, excludes the current
     * order, and — critically under the order-first flow — ignores pending
     * orders sharing the meta (they're retry leftovers, not double payments:
     * the meta is stamped BEFORE the charge now).
     */
    public function test_find_existing_order_for_conekta_id_detects_duplicate()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $paid = new WC_Order(1308);
        $paid->update_meta_data('conekta-order-id', 'ord_dup123');
        $paid->update_status('processing');
        $test_order_registry[1308] = $paid;

        // A PENDING order with the same meta (order-first retry leftover)
        // must NOT count as a duplicate.
        $pending = new WC_Order(1310);
        $pending->update_meta_data('conekta-order-id', 'ord_pending_x');
        $test_order_registry[1310] = $pending;

        $gateway = $this->createConfiguredGateway();
        $method = new ReflectionMethod($gateway, 'find_existing_order_for_conekta_id');
        $method->setAccessible(true);

        // Looking up from a different order id (1309) finds the paid one.
        $found = $method->invoke($gateway, 'ord_dup123', 1309);
        $this->assertNotFalse($found);
        $this->assertEquals(1308, $found->get_id());

        // Excluding the order that holds the meta returns false (no duplicate).
        $this->assertFalse($method->invoke($gateway, 'ord_dup123', 1308));

        // Unknown conekta order id -> no duplicate.
        $this->assertFalse($method->invoke($gateway, 'ord_other', 1309));

        // Pending order sharing the meta -> NOT a duplicate (retry allowed).
        $this->assertFalse($method->invoke($gateway, 'ord_pending_x', 1309));
    }

    /**
     * Classic checkout: a resubmission creates a second WC order while the
     * hidden conekta_order_id stays the same. The guard must NOT mark the
     * second order paid; it redirects the customer to the already-paid order.
     */
    public function test_process_payment_does_not_double_complete_on_resubmission()
    {
        global $test_order_registry;
        $test_order_registry = [];

        // Order 1308 was already paid with this Conekta order.
        $paid = new WC_Order(1308);
        $paid->update_meta_data('conekta-order-id', 'ord_dup123');
        $paid->update_status('processing');
        $test_order_registry[1308] = $paid;

        // Order 1309 is the duplicate WC order created by the resubmission.
        $dup = new WC_Order(1309);
        $test_order_registry[1309] = $dup;

        $gateway = $this->createConfiguredGateway();
        $_POST = ['conekta_order_id' => 'ord_dup123'];

        $result = $gateway->process_payment(1309);

        // Customer is sent to a success page (the already-paid order)...
        $this->assertEquals('success', $result['result']);
        $this->assertArrayHasKey('redirect', $result);
        // ...the duplicate order 1309 is NOT marked paid...
        $this->assertNotEquals('completed', $dup->get_status());
        $this->assertNotEquals('processing', $dup->get_status());
        // ...and it's cancelled so it doesn't linger as pending...
        $this->assertEquals('cancelled', $dup->get_status());
        // ...flagged as a duplicate so its emails are suppressed.
        $this->assertEquals('yes', $dup->get_meta(WC_Conekta_Gateway::DUPLICATE_ORDER_META));
    }

    /**
     * Blocks checkout (Store API): same resubmission scenario as classic.
     * process_payment_api must not mark the duplicate WC order paid; it sets
     * the result to success and redirects to the already-paid order.
     */
    public function test_process_payment_api_does_not_double_complete_on_resubmission()
    {
        global $test_order_registry;
        $test_order_registry = [];

        // Order 1308 was already paid with this Conekta order.
        $paid = new WC_Order(1308);
        $paid->update_meta_data('conekta-order-id', 'ord_dup123');
        $paid->update_status('processing');
        $test_order_registry[1308] = $paid;

        // Order 1309 is the duplicate WC order created by the resubmission.
        $dup = new WC_Order(1309);
        $test_order_registry[1309] = $dup;

        $gateway = $this->createConfiguredGateway();

        // Minimal stand-ins for the Store API PaymentContext / PaymentResult.
        $context = new class($dup) {
            public $order;
            public $payment_method = 'conekta';
            public $payment_data;
            public function __construct($order) {
                $this->order = $order;
                $this->payment_data = ['conekta_order_id' => 'ord_dup123'];
            }
        };
        $result = new class {
            public $status;
            public $redirect_url;
            public $payment_details = [];
            public function set_status($s) { $this->status = $s; }
            public function set_redirect_url($u) { $this->redirect_url = $u; }
            public function set_payment_details($d) { $this->payment_details = $d; }
        };

        $gateway->process_payment_api($context, $result);

        // Result is success with a redirect (to the already-paid order)...
        $this->assertEquals('success', $result->status);
        $this->assertNotEmpty($result->redirect_url);
        // ...the duplicate order 1309 is NOT marked paid...
        $this->assertNotEquals('completed', $dup->get_status());
        $this->assertNotEquals('processing', $dup->get_status());
        // ...and it's cancelled so it doesn't linger as pending...
        $this->assertEquals('cancelled', $dup->get_status());
        // ...flagged as a duplicate so its emails are suppressed.
        $this->assertEquals('yes', $dup->get_meta(WC_Conekta_Gateway::DUPLICATE_ORDER_META));
    }

    // -------------------------------------------------------
    // Duplicate-order email suppression: a WC order cancelled as a duplicate
    // must not email the customer (third-party "cancelled" emails included).
    // -------------------------------------------------------

    /** Only a flagged duplicate order is muted; everything else passes through. */
    public function test_suppress_duplicate_order_emails_only_mutes_flagged_orders()
    {
        $dup = new WC_Order(1309);
        $dup->update_meta_data(WC_Conekta_Gateway::DUPLICATE_ORDER_META, 'yes');
        $this->assertFalse(WC_Conekta_Gateway::suppress_duplicate_order_emails(true, $dup));
        $this->assertFalse(WC_Conekta_Gateway::suppress_duplicate_order_emails(false, $dup));

        $normal = new WC_Order(1308);
        $this->assertTrue(WC_Conekta_Gateway::suppress_duplicate_order_emails(true, $normal));
        $this->assertFalse(WC_Conekta_Gateway::suppress_duplicate_order_emails(false, $normal));

        // Emails whose object is not an order.
        $this->assertTrue(WC_Conekta_Gateway::suppress_duplicate_order_emails(true, new stdClass()));
        $this->assertTrue(WC_Conekta_Gateway::suppress_duplicate_order_emails(true, null));
        $this->assertTrue(WC_Conekta_Gateway::suppress_duplicate_order_emails(true));
    }

    /** The duplicate is flagged before cancelling; a paid order is left alone. */
    public function test_cancel_duplicate_order_flags_order_before_cancelling()
    {
        $gateway  = $this->createConfiguredGateway();
        $existing = new WC_Order(1308);
        $existing->update_status('processing');

        $ref = new ReflectionMethod(WC_Conekta_Gateway::class, 'cancel_duplicate_order');
        $ref->setAccessible(true);

        $dup = new WC_Order(1309);
        $ref->invoke($gateway, $dup, $existing);
        $this->assertEquals('cancelled', $dup->get_status());
        $this->assertTrue(WC_Conekta_Gateway::is_duplicate_order($dup));

        // A paid order is never touched, even if passed in by mistake.
        $paid = new WC_Order(1310);
        $paid->update_status('processing');
        $ref->invoke($gateway, $paid, $existing);
        $this->assertEquals('processing', $paid->get_status());
        $this->assertFalse(WC_Conekta_Gateway::is_duplicate_order($paid));
    }

    /** The suppression is hooked into every registered email id. */
    public function test_register_duplicate_order_email_suppression_hooks_every_registered_email()
    {
        global $test_added_filters;
        $test_added_filters = [];

        $mailer = new class {
            public function get_emails() {
                $mk = function ($id) { $e = new stdClass(); $e->id = $id; return $e; };
                return [
                    'WC_Email_Cancelled_Order'          => $mk('cancelled_order'),
                    'WC_Email_Customer_Processing_Order' => $mk('customer_processing_order'),
                    'Third_Party_Customer_Cancelled'    => $mk('customer_cancelled_order'),
                    'Broken_Email_Without_Id'           => new stdClass(),
                ];
            }
        };

        WC_Conekta_Gateway::register_duplicate_order_email_suppression($mailer);

        $hooked = array_column($test_added_filters, 'hook');
        $this->assertEqualsCanonicalizing([
            'woocommerce_email_enabled_cancelled_order',
            'woocommerce_email_enabled_customer_processing_order',
            'woocommerce_email_enabled_customer_cancelled_order',
        ], $hooked);
        foreach ($test_added_filters as $f) {
            $this->assertSame([WC_Conekta_Gateway::class, 'suppress_duplicate_order_emails'], $f['callback']);
            $this->assertSame(2, $f['args']);
        }

        // Not a mailer: ignored.
        $test_added_filters = [];
        WC_Conekta_Gateway::register_duplicate_order_email_suppression(null);
        WC_Conekta_Gateway::register_duplicate_order_email_suppression(new stdClass());
        $this->assertSame([], $test_added_filters);
    }

    // -------------------------------------------------------
    // Order-first blocks flow (6.2.0): the WC order is created, validated
    // and LINKED before any money moves. process_payment_api no longer
    // expects a paid Conekta order — it prepares an unpaid one and hands the
    // JS a conekta_pending_payment flag; the charge fires afterwards.
    // -------------------------------------------------------

    /**
     * Minimal stand-ins for the Store API PaymentContext / PaymentResult.
     */
    private function blocksPaymentContext(WC_Order $order, string $conekta_order_id, string $payment_method = 'conekta')
    {
        return new class($order, $conekta_order_id, $payment_method) {
            public $order;
            public $payment_method;
            public $payment_data;
            public function __construct($order, $conekta_order_id, $payment_method) {
                $this->order          = $order;
                $this->payment_method = $payment_method;
                $this->payment_data   = $conekta_order_id !== '' ? ['conekta_order_id' => $conekta_order_id] : [];
            }
        };
    }

    private function blocksPaymentResult()
    {
        return new class {
            public $status;
            public $redirect_url;
            public $payment_details = [];
            public function set_status($s) { $this->status = $s; }
            public function set_redirect_url($u) { $this->redirect_url = $u; }
            public function set_payment_details($d) { $this->payment_details = $d; }
        };
    }

    /**
     * Gateway wired to a fake OrdersApi that answers getOrderById with the
     * given payment status/amount and records updateOrder calls.
     */
    private function blocksGatewayWithApi(string $payment_status, int $amount_cents, &$api_spy = null)
    {
        $conekta_order = $this->createMock(\Conekta\Model\OrderResponse::class);
        $conekta_order->method('getPaymentStatus')->willReturn($payment_status);
        $conekta_order->method('getAmount')->willReturn($amount_cents);
        $conekta_order->method('getCharges')->willReturn(null);

        $api = $this->getMockBuilder(\Conekta\Api\OrdersApi::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrderById', 'updateOrder'])
            ->getMock();
        $api->method('getOrderById')->willReturn($conekta_order);
        $api_spy = $api;

        Conekta_Gateway_With_Fake_Api::$fake_api = $api;

        $gateway = $this->createPartialMock(Conekta_Gateway_With_Fake_Api::class, []);
        // createPartialMock skips the constructor: restore the two fields the
        // handler reads (the payment_method match and the API key).
        $gateway->id = 'conekta';
        $ref  = new ReflectionClass(WC_Conekta_Gateway::class);
        $prop = $ref->getProperty('settings');
        $prop->setAccessible(true);
        $prop->setValue($gateway, ['cards_api_key' => 'key_test_123']);

        return $gateway;
    }

    /**
     * The heart of order-first: an UNPAID Conekta order is prepared — amount
     * verified, reference_id + real customer PUT onto it, reverse meta stamped
     * on the (validated, pre-existing) WC order — and NOTHING is completed:
     * the charge hasn't happened yet. The JS reads conekta_pending_payment
     * from payment_details and fires it.
     */
    public function test_process_payment_api_order_first_prepares_an_unpaid_order_without_completing()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $order = new WC_Order(3401);
        $order->set_status('pending'); // Store API already promoted the draft
        $order->set_customer_id(13385); // logged-in shopper
        $test_order_registry[3401] = $order;

        $gateway = $this->blocksGatewayWithApi('pending_payment', 10000, $api);
        // The pre-charge PUT is the moment reference_id + the real customer
        // reach Conekta — the link the 2026-08-04 double charge never had.
        $captured_update = null;
        $api->expects($this->once())->method('updateOrder')
            ->willReturnCallback(function ($id, $update) use (&$captured_update) {
                $captured_update = $update;
                return null;
            });

        $context = $this->blocksPaymentContext($order, 'ord_unpaid_1');
        $result  = $this->blocksPaymentResult();

        $gateway->process_payment_api($context, $result);

        $this->assertEquals('success', $result->status, 'success means "placed and ready to charge", not "paid"');
        $this->assertSame('true', $result->payment_details['conekta_pending_payment'] ?? null);
        $this->assertSame('ord_unpaid_1', $result->payment_details['conekta_order_id'] ?? null);
        $this->assertSame('3401', $result->payment_details['wc_order_id'] ?? null);
        $this->assertSame($order->get_order_key(), $result->payment_details['wc_order_key'] ?? null);
        $this->assertNotEmpty($result->redirect_url, 'fallback redirect for Blocks without the observer');

        // The two-way link exists BEFORE any charge...
        $this->assertSame('ord_unpaid_1', $order->get_meta('conekta-order-id'),
            'the WC order must carry the Conekta id pre-charge so a lost confirm is webhook-recoverable');
        // ...and the order was NOT completed (no money has moved).
        $this->assertSame('pending', $order->get_status());

        // The pre-charge PUT carries reference_id AND the WooCommerce user
        // behind the order — traceable from the Conekta panel.
        $this->assertNotNull($captured_update, 'the pre-charge PUT ran');
        $put_metadata = $captured_update->getMetadata();
        $this->assertSame('3401', $put_metadata['reference_id'] ?? null);
        $this->assertSame('13385', $put_metadata['woocommerce_customer_id'] ?? null);

        Conekta_Gateway_With_Fake_Api::$fake_api = null;
    }

    /**
     * The pre-charge amount gate: a Conekta order holding a different total
     * than the WC order the customer just placed is refused — cleanly, since
     * under order-first nothing has been charged yet. No PUT, no link, no
     * completion.
     */
    public function test_process_payment_api_amount_mismatch_fails_before_any_charge()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $order = new WC_Order(3402); // stub total: 100.00 => 10000 cents
        $order->set_status('pending');
        $test_order_registry[3402] = $order;

        $gateway = $this->blocksGatewayWithApi('pending_payment', 87550, $api);
        $api->expects($this->never())->method('updateOrder');

        $context = $this->blocksPaymentContext($order, 'ord_stale_amount');
        $result  = $this->blocksPaymentResult();

        $gateway->process_payment_api($context, $result);

        $this->assertEquals('failure', $result->status);
        $this->assertNotEmpty($result->payment_details['error'] ?? '');
        $this->assertArrayNotHasKey('conekta_pending_payment', $result->payment_details);
        $this->assertSame('', (string) $order->get_meta('conekta-order-id'), 'a refused order must not be linked');

        Conekta_Gateway_With_Fake_Api::$fake_api = null;
    }

    /**
     * The post-charge exception stays: a Conekta order that is ALREADY paid
     * (wallet buttons charge inside the iframe without Place Order; a retry
     * resubmits the id of a successful charge) is completed here — never
     * prepared, never charged again.
     */
    public function test_process_payment_api_completes_an_already_paid_order()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $order = new WC_Order(3403);
        $order->set_status('checkout-draft'); // wallet: charge landed while still a draft
        $test_order_registry[3403] = $order;

        $gateway = $this->blocksGatewayWithApi('paid', 10000, $api);
        $api->expects($this->never())->method('updateOrder'); // paid orders reject updates

        $context = $this->blocksPaymentContext($order, 'ord_wallet_paid');
        $result  = $this->blocksPaymentResult();

        $gateway->process_payment_api($context, $result);

        $this->assertEquals('success', $result->status);
        $this->assertArrayNotHasKey('conekta_pending_payment', $result->payment_details,
            'a completed payment must not ask the JS to charge');
        $this->assertEquals('completed', $order->get_status(), 'the draft was promoted and paid');

        Conekta_Gateway_With_Fake_Api::$fake_api = null;
    }

    /**
     * No conekta_order_id in payment_data: refuse cleanly. Under order-first
     * this is guaranteed pre-charge (the JS only charges AFTER this handler
     * answers), so failing here costs the customer nothing.
     */
    public function test_process_payment_api_fails_without_conekta_order_id()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $order = new WC_Order(3404);
        $test_order_registry[3404] = $order;

        $gateway = $this->createConfiguredGateway();
        $context = $this->blocksPaymentContext($order, '');
        $result  = $this->blocksPaymentResult();

        $gateway->process_payment_api($context, $result);

        $this->assertEquals('failure', $result->status);
        $this->assertNotEmpty($result->payment_details['error'] ?? '');
        $this->assertNotEquals('completed', $order->get_status());
    }

    // -------------------------------------------------------
    // Double-charge guard: TWO Conekta orders for the same cart
    // -------------------------------------------------------

    /**
     * OrdersApi stand-in for the paid-order guard: records the ids it was asked
     * about and answers with a fixed payment_status (or throws).
     */
    private function fakeOrdersApi(string $payment_status, bool $throws = false)
    {
        return new class($payment_status, $throws) {
            public array $asked = [];
            private string $status;
            private bool $throws;
            public function __construct($status, $throws) {
                $this->status = $status;
                $this->throws = $throws;
            }
            public function getOrderById($id, $locale = 'es', $x = null, $client = null) {
                $this->asked[] = $id;
                if ($this->throws) {
                    throw new Exception('API unreachable');
                }
                return new class($this->status) {
                    private string $status;
                    public function __construct($status) { $this->status = $status; }
                    public function getPaymentStatus() { return $this->status; }
                };
            }
        };
    }

    /**
     * Gateway whose complete_wc_order_from_conekta is stubbed, so the guard can
     * be exercised without hitting the API.
     */
    private function createGatewayWithStubbedCompletion(array $outcome)
    {
        $gateway = $this->createPartialMock(WC_Conekta_Gateway::class, ['complete_wc_order_from_conekta']);
        $gateway->method('complete_wc_order_from_conekta')->willReturn($outcome);

        $ref  = new ReflectionClass($gateway);
        $prop = $ref->getProperty('settings');
        $prop->setAccessible(true);
        $prop->setValue($gateway, ['cards_api_key' => 'key_test_123']);

        return $gateway;
    }

    /**
     * find_wc_order_by_conekta_id resolves the WC order behind a Conekta order,
     * preferring the one that already collected the payment over a pending
     * retry leftover, and finding blocks' checkout-draft orders (which
     * wc_get_orders() omits by default).
     */
    public function test_find_wc_order_by_conekta_id_prefers_the_paid_order()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $pending = new WC_Order(2001);
        $pending->update_meta_data('conekta-order-id', 'ord_paid_1');
        $test_order_registry[2001] = $pending;

        $paid = new WC_Order(2002);
        $paid->update_meta_data('conekta-order-id', 'ord_paid_1');
        $paid->update_status('processing');
        $test_order_registry[2002] = $paid;

        $draft = new WC_Order(2003);
        $draft->update_meta_data('conekta-order-id', 'ord_draft_1');
        $draft->update_status('checkout-draft');
        $test_order_registry[2003] = $draft;

        $this->assertEquals(2002, WC_Conekta_REST_API::find_wc_order_by_conekta_id('ord_paid_1')->get_id());
        $this->assertEquals(2003, WC_Conekta_REST_API::find_wc_order_by_conekta_id('ord_draft_1')->get_id());
        $this->assertNull(WC_Conekta_REST_API::find_wc_order_by_conekta_id('ord_unknown'));
        $this->assertNull(WC_Conekta_REST_API::find_wc_order_by_conekta_id(''));
    }

    /**
     * The bug this guards: the charge succeeded but the WC order never got
     * completed (confirm lost / 3DS navigated away), so /checkout-request went
     * on to create a REPLACEMENT Conekta order and the customer paid twice.
     * A paid order must never be replaced — it must be recovered: complete the
     * WC order it belongs to and hand back a redirect to it.
     */
    public function test_paid_order_recovery_refuses_to_replace_a_paid_conekta_order()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $pending = new WC_Order(279113);
        $pending->update_meta_data('conekta-order-id', 'ord_first_charge');
        $test_order_registry[279113] = $pending;

        $api      = $this->fakeOrdersApi('paid');
        $gateway  = $this->createGatewayWithStubbedCompletion(['success' => true]);
        $response = WC_Conekta_REST_API::paid_order_recovery($gateway, $api, 'ord_first_charge');

        $this->assertIsArray($response);
        $this->assertSame(WC_Conekta_REST_API::MODE_ALREADY_PAID, $response['mode']);
        $this->assertSame('ord_first_charge', $response['conekta_order_id']);
        // A redirect means the orphaned payment was reconciled onto its WC order.
        $this->assertNotEmpty($response['redirect']);
        // No checkout_request_id: there is nothing for the frontend to mount.
        $this->assertArrayNotHasKey('checkout_request_id', $response);
        $this->assertSame(['ord_first_charge'], $api->asked);
    }

    /**
     * An unpaid order is the normal case — the guard must stay out of the way
     * so the usual recreate/update paths keep working.
     */
    public function test_paid_order_recovery_returns_null_for_an_unpaid_order()
    {
        $gateway = $this->createGatewayWithStubbedCompletion(['success' => true]);

        $this->assertNull(WC_Conekta_REST_API::paid_order_recovery(
            $gateway,
            $this->fakeOrdersApi('pending_payment'),
            'ord_not_paid'
        ));
    }

    /**
     * Fails OPEN on an API error: a Conekta hiccup must not block checkouts.
     */
    public function test_paid_order_recovery_fails_open_when_the_api_errors()
    {
        $gateway = $this->createGatewayWithStubbedCompletion(['success' => true]);

        $this->assertNull(WC_Conekta_REST_API::paid_order_recovery(
            $gateway,
            $this->fakeOrdersApi('paid', true),
            'ord_unreachable'
        ));
    }

    /**
     * Fails CLOSED when the payment is real but no WC order can be completed:
     * still "already paid" (so the caller refuses to create a replacement) and
     * no redirect. Blocking beats charging the customer a second time; the
     * order.paid webhook is what reconciles it.
     */
    public function test_paid_order_recovery_blocks_even_when_no_wc_order_is_found()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $gateway  = $this->createGatewayWithStubbedCompletion(['success' => false, 'error' => 'x']);
        $response = WC_Conekta_REST_API::paid_order_recovery($gateway, $this->fakeOrdersApi('paid'), 'ord_orphan');

        $this->assertSame(WC_Conekta_REST_API::MODE_ALREADY_PAID, $response['mode']);
        $this->assertArrayNotHasKey('redirect', $response);
        $this->assertNotEmpty($response['message']);
    }

    /**
     * The paid-payment recovery can land on a Blocks order still in
     * 'checkout-draft': the charge went through but the Store API checkout that
     * would have finalized the draft failed. `payment_complete()` is a SILENT
     * no-op on a draft, so completing it directly would report success while
     * leaving the paid order invisible in the admin — the order must be
     * promoted first (via mark_order_paid).
     */
    public function test_complete_wc_order_from_conekta_pays_a_blocks_checkout_draft()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $draft = new WC_Order(2500);
        $draft->set_status('checkout-draft');
        $test_order_registry[2500] = $draft;

        // WC_Order stub total is 100.00 → 10000 cents.
        $conekta_order = $this->createMock(\Conekta\Model\OrderResponse::class);
        $conekta_order->method('getPaymentStatus')->willReturn('paid');
        $conekta_order->method('getAmount')->willReturn(10000);
        $conekta_order->method('getCharges')->willReturn(null);

        $api = $this->createMock(\Conekta\Api\OrdersApi::class);
        $api->method('getOrderById')->willReturn($conekta_order);
        Conekta_Gateway_With_Fake_Api::$fake_api = $api;

        $gateway = $this->createPartialMock(Conekta_Gateway_With_Fake_Api::class, []);
        $ref     = new ReflectionClass(WC_Conekta_Gateway::class);
        $prop    = $ref->getProperty('settings');
        $prop->setAccessible(true);
        $prop->setValue($gateway, ['cards_api_key' => 'key_test_123']);

        $outcome = $gateway->complete_wc_order_from_conekta($draft, 'ord_draft_paid');

        $this->assertTrue($outcome['success'], 'draft order completion reported success');
        $this->assertEquals('completed', $draft->get_status(), 'the draft was promoted and completed');
        $this->assertEquals('ord_draft_paid', $draft->get_meta('_transaction_id'));

        Conekta_Gateway_With_Fake_Api::$fake_api = null;
    }

    /**
     * The state-less variant — the path that actually produced the duplicate
     * charges: reloading /checkout/ (or a 3DS challenge navigating the page)
     * wipes our checkout-state transient. WooCommerce still remembers the order
     * awaiting payment, and that order carries the conekta-order-id stamped
     * before the charge, which is enough to detect the payment.
     */
    public function test_recovery_without_state_uses_the_wc_order_awaiting_payment()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $pending = new WC_Order(279113);
        $pending->update_meta_data('conekta-order-id', 'ord_first_charge');
        $test_order_registry[279113] = $pending;

        WC()->session->set('order_awaiting_payment', 279113);
        WC()->session->set('store_api_draft_order', 0);

        $gateway = $this->createGatewayWithStubbedCompletion(['success' => true]);
        $method  = new ReflectionMethod(WC_Conekta_REST_API::class, 'recover_paid_payment_without_state');
        $method->setAccessible(true);

        $response = $method->invoke(null, $gateway, $this->fakeOrdersApi('paid'));

        $this->assertIsArray($response);
        $this->assertSame(WC_Conekta_REST_API::MODE_ALREADY_PAID, $response['mode']);
        $this->assertNotEmpty($response['redirect']);

        WC()->session->set('order_awaiting_payment', 0);
    }

    /**
     * The failure reproduced in staging: the session anchor is GONE (no
     * order_awaiting_payment, no Blocks draft) and the guard used to give up
     * there — answering `mode: create` and handing the customer a second
     * payable Conekta order on top of a payment that was already charged. The
     * customer's own recent unpaid order carrying a conekta-order-id must be
     * found without any session state.
     */
    public function test_recovery_without_state_finds_the_payment_when_the_session_anchor_is_gone()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $pending = new WC_Order(279114);
        $pending->update_meta_data('conekta-order-id', 'ord_orphaned');
        $test_order_registry[279114] = $pending;

        WC()->session->set('order_awaiting_payment', 0);
        WC()->session->set('store_api_draft_order', 0);

        $gateway = $this->createGatewayWithStubbedCompletion(['success' => true]);
        $method  = new ReflectionMethod(WC_Conekta_REST_API::class, 'recover_paid_payment_without_state');
        $method->setAccessible(true);

        $response = $method->invoke(null, $gateway, $this->fakeOrdersApi('paid'), 'cliente@example.com');

        $this->assertIsArray($response, 'the orphaned payment was found without the session anchor');
        $this->assertSame(WC_Conekta_REST_API::MODE_ALREADY_PAID, $response['mode']);
        $this->assertNotEmpty($response['redirect']);
    }

    /**
     * Fails CLOSED once a charge may already exist: if Conekta cannot be reached
     * to tell whether the in-flight order was charged, refuse to create a
     * replacement instead of quietly handing over a second payable order. A
     * blocked checkout is recoverable; a double charge is not.
     */
    public function test_recovery_without_state_refuses_to_create_when_conekta_is_unreachable()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $pending = new WC_Order(279115);
        $pending->update_meta_data('conekta-order-id', 'ord_unverifiable');
        $test_order_registry[279115] = $pending;

        WC()->session->set('order_awaiting_payment', 0);
        WC()->session->set('store_api_draft_order', 0);

        $gateway = $this->createGatewayWithStubbedCompletion(['success' => true]);
        $method  = new ReflectionMethod(WC_Conekta_REST_API::class, 'recover_paid_payment_without_state');
        $method->setAccessible(true);

        $response = $method->invoke(null, $gateway, $this->fakeOrdersApi('paid', true), 'cliente@example.com');

        $this->assertIsArray($response);
        $this->assertFalse($response['success']);
        $this->assertSame(WC_Conekta_REST_API::CODE_VERIFICATION_UNAVAILABLE, $response['code']);
        $this->assertArrayNotHasKey('checkout_request_id', $response);
    }

    /**
     * A normal first checkout must not pay the cost of the guard: an in-flight
     * order with no Conekta link (or no shopper to scope the lookup to) means
     * there is nothing to recover, and no API call is made.
     */
    public function test_recovery_without_state_stays_out_of_the_way_on_a_normal_checkout()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $unlinked = new WC_Order(279116);
        $test_order_registry[279116] = $unlinked;

        WC()->session->set('order_awaiting_payment', 0);
        WC()->session->set('store_api_draft_order', 0);

        $gateway = $this->createGatewayWithStubbedCompletion(['success' => true]);
        $api     = $this->fakeOrdersApi('paid');
        $method  = new ReflectionMethod(WC_Conekta_REST_API::class, 'recover_paid_payment_without_state');
        $method->setAccessible(true);

        $this->assertNull($method->invoke(null, $gateway, $api, 'cliente@example.com'));
        $this->assertSame([], $api->asked, 'no Conekta read for an order with no conekta-order-id');

        // Guest with no email yet: nothing to scope the lookup to.
        $linked = new WC_Order(279117);
        $linked->update_meta_data('conekta-order-id', 'ord_someone_else');
        $test_order_registry[279117] = $linked;
        $this->assertNull($method->invoke(null, $gateway, $api, ''));
        $this->assertSame([], $api->asked, 'no Conekta read without a shopper to scope to');
    }

    /**
     * A finished order must not block the next purchase: when the order
     * awaiting payment already collected its payment there is nothing to
     * recover, so /checkout-request goes on to create a fresh Conekta order.
     */
    public function test_recovery_without_state_allows_a_new_purchase_after_a_completed_order()
    {
        global $test_order_registry;
        $test_order_registry = [];

        $done = new WC_Order(279113);
        $done->update_meta_data('conekta-order-id', 'ord_first_charge');
        $done->update_status('processing');
        $test_order_registry[279113] = $done;

        WC()->session->set('order_awaiting_payment', 279113);
        WC()->session->set('store_api_draft_order', 0);

        $gateway = $this->createGatewayWithStubbedCompletion(['success' => true]);
        $api     = $this->fakeOrdersApi('paid');
        $method  = new ReflectionMethod(WC_Conekta_REST_API::class, 'recover_paid_payment_without_state');
        $method->setAccessible(true);

        $this->assertNull($method->invoke(null, $gateway, $api));
        // Not even an API read: the WC order status settles it locally.
        $this->assertSame([], $api->asked);

        WC()->session->set('order_awaiting_payment', 0);
    }

    // -------------------------------------------------------
    // check_order_status (via Mockoon)
    // -------------------------------------------------------

    // -------------------------------------------------------
    // Webhook order.paid reconfirmation (case 4)
    // -------------------------------------------------------

    /**
     * @group mockoon
     */
    public function test_webhook_reconfirm_order_paid()
    {
        $this->requireMockoon();

        $api = WC_Conekta_Plugin::get_api_instance('key_test_123', (new WC_Conekta_Plugin())->version);

        // Simulates webhook flow: Conekta sends order.paid, plugin reconfirms via API
        $result = WC_Conekta_Plugin::check_order_status($api, 'ord_2znsJ8YNbNoDDsN3p', ['paid']);
        $this->assertTrue($result);
    }

    /**
     * @group mockoon
     */
    public function test_webhook_reconfirm_order_status_mismatch()
    {
        $this->requireMockoon();

        $api = WC_Conekta_Plugin::get_api_instance('key_test_123', (new WC_Conekta_Plugin())->version);

        // Webhook says paid but API returns a different status — should reject
        $result = WC_Conekta_Plugin::check_order_status($api, 'ord_2znsJ8YNbNoDDsN3p', ['expired']);
        $this->assertFalse($result);
    }

    /**
     * @group mockoon
     */
    public function test_webhook_reconfirm_order_expired()
    {
        $this->requireMockoon();

        $api = WC_Conekta_Plugin::get_api_instance('key_test_123', (new WC_Conekta_Plugin())->version);

        $result = WC_Conekta_Plugin::check_order_status($api, 'ord_2znsJ8YNbNoDDsNes', ['expired', 'canceled']);
        $this->assertTrue($result);
    }

    /**
     * @group mockoon
     */
    public function test_webhook_reconfirm_expired_rejects_paid()
    {
        $this->requireMockoon();

        $api = WC_Conekta_Plugin::get_api_instance('key_test_123', (new WC_Conekta_Plugin())->version);

        // Order is expired but we check for paid — should reject
        $result = WC_Conekta_Plugin::check_order_status($api, 'ord_2znsJ8YNbNoDDsNes', ['paid']);
        $this->assertFalse($result);
    }

    // -------------------------------------------------------
    // check_if_payment_payment_method_webhook
    // -------------------------------------------------------

    public function test_webhook_payment_method_matches()
    {
        $event = [
            'data' => [
                'object' => [
                    'metadata' => [
                        'payment_method' => 'WC_Conekta_Gateway',
                    ],
                ],
            ],
        ];

        // Should not exit — payment method matches
        // If it doesn't match, the method calls exit() which would kill the test
        // So we just verify no exception is thrown
        WC_Conekta_Plugin::check_if_payment_payment_method_webhook('WC_Conekta_Gateway', $event);
        $this->assertTrue(true);
    }

    // -------------------------------------------------------
    // Discount / Coupon handling
    // -------------------------------------------------------

    public function test_discount_lines_built_from_coupons()
    {
        $order = new WC_Order(500);
        $order->set_coupons([
            ['name' => 'VERANO20', 'type' => 'percent', 'discount_amount' => 50.00],
            ['name' => 'ENVIOGRATIS', 'type' => 'fixed_cart', 'discount_amount' => 100.00],
        ]);

        $data = ckpg_get_request_data($order);

        $this->assertNotEmpty($data['discount_lines']);
        $this->assertCount(2, $data['discount_lines']);

        $this->assertEquals('VERANO20', $data['discount_lines'][0]['code']);
        $this->assertEquals(5000, $data['discount_lines'][0]['amount']);

        $this->assertEquals('ENVIOGRATIS', $data['discount_lines'][1]['code']);
        $this->assertEquals(10000, $data['discount_lines'][1]['amount']);
    }

    public function test_discount_lines_empty_without_coupons()
    {
        $order = new WC_Order(501);
        $data = ckpg_get_request_data($order);

        $discounts = $data['discount_lines'] ?? [];
        $this->assertEmpty($discounts);
    }

    public function test_order_request_includes_discount_lines()
    {
        $order = new WC_Order(502);
        $order->set_coupons([
            ['name' => 'DESC10', 'type' => 'percent', 'discount_amount' => 10.00],
            ['name' => 'PROMO50', 'type' => 'fixed_cart', 'discount_amount' => 50.00],
        ]);

        // Build the request data exactly as process_conekta_payment_for_order does
        $data = ckpg_get_request_data($order);
        $fees_formatted = ckpg_build_get_fees($order->get_fees());
        $discount_lines = ckpg_build_discount_lines($data);
        $discount_lines = array_merge($discount_lines, $fees_formatted['discounts']);

        $rq = new \Conekta\Model\OrderRequest([
            'currency' => $data['currency'],
            'discount_lines' => $discount_lines,
            'line_items' => [],
            'shipping_lines' => ckpg_build_shipping_lines($data),
            'tax_lines' => [],
            'customer_info' => ckpg_build_customer_info($data),
        ]);

        // Validate the OrderRequest has the discount lines
        $requestBody = json_decode($rq->__toString(), true);

        $this->assertNotEmpty($requestBody['discount_lines']);
        $this->assertCount(2, $requestBody['discount_lines']);

        $this->assertEquals('DESC10', $requestBody['discount_lines'][0]['code']);
        $this->assertEquals(1000, $requestBody['discount_lines'][0]['amount']);
        $this->assertEquals('coupon', $requestBody['discount_lines'][0]['type']);

        $this->assertEquals('PROMO50', $requestBody['discount_lines'][1]['code']);
        $this->assertEquals(5000, $requestBody['discount_lines'][1]['amount']);
        $this->assertEquals('coupon', $requestBody['discount_lines'][1]['type']);
    }

    // -------------------------------------------------------
    // ckpg_build_line_items — price-level discount via &$price_level_discount
    // -------------------------------------------------------

    public function test_build_line_items_no_discount_when_regular_price_unset()
    {
        $items = [[
            'line_subtotal' => 800.00,
            'qty'           => 2,
            'product_id'    => 99,
            'name'          => 'No Regular Price',
            'variation_id'  => 0,
        ]];

        $discount = 0;
        $line_items = ckpg_build_line_items($items, '5.4.12', $discount);

        $this->assertEquals(0, $discount);
        $this->assertEquals(40000, $line_items[0]['unit_price']); // 800/2 * 100
    }

    public function test_build_line_items_uses_effective_price_no_dynamic_pricing()
    {
        // A product on sale (regular 500, effective 400) must be sent at the
        // EFFECTIVE price with NO dynamic_pricing discount synthesized.
        $this->registerProduct(10, 500.00);

        $items = [[
            'line_subtotal' => 800.00, // effective: 400 each × 2
            'qty'           => 2,
            'product_id'    => 10,
            'name'          => 'Discounted Product',
            'variation_id'  => 0,
        ]];

        $discount = 0;
        $line_items = ckpg_build_line_items($items, '5.4.12', $discount);

        // unit_price = effective price (800/2 = 400 → 40000), NOT the regular.
        $this->assertEquals(40000, $line_items[0]['unit_price']);
        // No price-level discount is produced anymore.
        $this->assertEquals(0, $discount);
    }

    public function test_build_line_items_mixed_products_all_at_effective_price()
    {
        $this->registerProduct(10, 500.00); // regular=500, effective=400
        $this->registerProduct(20, 300.00); // regular=300, effective=300

        $items = [
            [
                'line_subtotal' => 800.00, // 400 × 2
                'qty'           => 2,
                'product_id'    => 10,
                'name'          => 'Discounted',
                'variation_id'  => 0,
            ],
            [
                'line_subtotal' => 300.00, // 300 × 1 (no discount)
                'qty'           => 1,
                'product_id'    => 20,
                'name'          => 'Full Price',
                'variation_id'  => 0,
            ],
        ];

        $discount = 0;
        $line_items = ckpg_build_line_items($items, '5.4.12', $discount);

        $this->assertCount(2, $line_items);
        $this->assertEquals(40000, $line_items[0]['unit_price']); // effective, not regular
        $this->assertEquals(30000, $line_items[1]['unit_price']); // unchanged
        $this->assertEquals(0, $discount); // no dynamic_pricing produced
    }

    public function test_build_line_items_backward_compatible_without_third_param()
    {
        $items = [[
            'line_subtotal' => 500.00,
            'qty'           => 1,
            'product_id'    => 99,
            'name'          => 'Simple',
            'variation_id'  => 0,
        ]];

        // Called WITHOUT the third parameter (old callers)
        $line_items = ckpg_build_line_items($items, '5.4.12');

        $this->assertCount(1, $line_items);
        $this->assertEquals(50000, $line_items[0]['unit_price']);
    }

    // -------------------------------------------------------
    // ckpg_build_line_items — line items always carry the EFFECTIVE net
    // price and never synthesize a dynamic_pricing discount (BE-924).
    // The original bug (tax reported as a discount) is gone simply because
    // no price-level discount line is produced at all; tax stays in tax_lines.
    // -------------------------------------------------------

    public function test_build_line_items_tax_inclusive_no_false_discount()
    {
        global $test_prices_include_tax;
        $test_prices_include_tax = true;

        // Regular price entered tax-inclusive: 2610 gross = 2250 net @ 16% IVA.
        $this->registerProduct(10, 2610.00);

        $items = [[
            'line_subtotal' => 2250.00, // WooCommerce stores the NET subtotal
            'qty'           => 1,
            'product_id'    => 10,
            'name'          => 'Tax Inclusive Product',
            'variation_id'  => 0,
        ]];

        $discount = 0;
        $line_items = ckpg_build_line_items($items, '5.4.12', $discount);

        // The IVA is NOT a discount; no dynamic_pricing produced.
        $this->assertEquals(0, $discount);
        // unit_price is the net line subtotal: 2250 * 100.
        $this->assertEquals(225000, $line_items[0]['unit_price']);
    }

    public function test_build_line_items_tax_inclusive_sale_uses_effective_price()
    {
        global $test_prices_include_tax;
        $test_prices_include_tax = true;

        // Regular gross 2610. Sold for net 2000 (a real sale).
        $this->registerProduct(10, 2610.00);

        $items = [[
            'line_subtotal' => 2000.00, // net effective price
            'qty'           => 1,
            'product_id'    => 10,
            'name'          => 'Tax Inclusive Discounted',
            'variation_id'  => 0,
        ]];

        $discount = 0;
        $line_items = ckpg_build_line_items($items, '5.4.12', $discount);

        // unit_price = effective net price (2000), NOT the regular; no discount.
        $this->assertEquals(200000, $line_items[0]['unit_price']);
        $this->assertEquals(0, $discount);
    }

    public function test_build_line_items_tax_exclusive_sale_uses_effective_price()
    {
        global $test_prices_include_tax;
        $test_prices_include_tax = false; // explicit: prices entered net

        // Net regular 500, effective 400.
        $this->registerProduct(10, 500.00);

        $items = [[
            'line_subtotal' => 800.00, // 400 each x 2
            'qty'           => 2,
            'product_id'    => 10,
            'name'          => 'Tax Exclusive Discounted',
            'variation_id'  => 0,
        ]];

        $discount = 0;
        $line_items = ckpg_build_line_items($items, '5.4.12', $discount);

        // unit_price = effective price (400), no dynamic_pricing produced.
        $this->assertEquals(40000, $line_items[0]['unit_price']);
        $this->assertEquals(0, $discount);
    }

    // -------------------------------------------------------
    // ckpg_build_line_items — tax_included metadata flag
    // -------------------------------------------------------

    public function test_build_line_items_metadata_tax_included_true_when_inclusive()
    {
        global $test_prices_include_tax;
        $test_prices_include_tax = true;

        $this->registerProduct(10, 2610.00); // taxable by default

        $items = [[
            'line_subtotal' => 2250.00,
            'qty'           => 1,
            'product_id'    => 10,
            'name'          => 'Tax Inclusive Product',
            'variation_id'  => 0,
        ]];

        $line_items = ckpg_build_line_items($items, '5.4.12');

        $this->assertTrue($line_items[0]['metadata']['tax_included']);
    }

    public function test_build_line_items_metadata_tax_included_false_when_exclusive()
    {
        global $test_prices_include_tax;
        $test_prices_include_tax = false;

        $this->registerProduct(10, 500.00);

        $items = [[
            'line_subtotal' => 500.00,
            'qty'           => 1,
            'product_id'    => 10,
            'name'          => 'Tax Exclusive Product',
            'variation_id'  => 0,
        ]];

        $line_items = ckpg_build_line_items($items, '5.4.12');

        $this->assertFalse($line_items[0]['metadata']['tax_included']);
    }

    public function test_build_line_items_metadata_tax_included_false_for_exempt_product()
    {
        global $test_prices_include_tax;
        $test_prices_include_tax = true; // store is inclusive...

        // ...but this product is tax-exempt, so its price carries no tax.
        $this->registerProduct(10, 500.00, 0, '', false);

        $items = [[
            'line_subtotal' => 500.00,
            'qty'           => 1,
            'product_id'    => 10,
            'name'          => 'Tax Exempt Product',
            'variation_id'  => 0,
        ]];

        $line_items = ckpg_build_line_items($items, '5.4.12');

        $this->assertFalse($line_items[0]['metadata']['tax_included']);
    }

    // -------------------------------------------------------
    // ckpg_item_tax_included — store + product taxability matrix
    // -------------------------------------------------------

    public function test_item_tax_included_matrix()
    {
        global $test_prices_include_tax;
        $taxable = new WC_Product(0); // stub is taxable by default

        $test_prices_include_tax = true;
        $this->assertTrue(ckpg_item_tax_included($taxable));

        $test_prices_include_tax = false;
        $this->assertFalse(ckpg_item_tax_included($taxable));
    }

    // -------------------------------------------------------
    // ckpg_build_get_fees — negative fees as discount lines
    // -------------------------------------------------------

    public function test_build_get_fees_separates_positive_and_negative_fees()
    {
        $fees = [
            new class {
                public function get_total() { return -150.00; }
                public function get_name() { return 'Dynamic Pricing Discount'; }
            },
            new class {
                public function get_total() { return 50.00; }
                public function get_name() { return 'Service Fee'; }
            },
            new class {
                public function get_total() { return -25.00; }
                public function get_name() { return 'Loyalty Discount'; }
            },
        ];

        $result = ckpg_build_get_fees($fees);

        // Negative fees → discounts
        $this->assertCount(2, $result['discounts']);
        $this->assertEquals('Dynamic Pricing Discount', $result['discounts'][0]['code']);
        $this->assertEquals(15000, $result['discounts'][0]['amount']);
        $this->assertEquals('campaign', $result['discounts'][0]['type']);
        $this->assertEquals('Loyalty Discount', $result['discounts'][1]['code']);
        $this->assertEquals(2500, $result['discounts'][1]['amount']);

        // Positive fees → fees (tax_lines in Conekta)
        $this->assertCount(1, $result['fees']);
        $this->assertEquals('Service Fee', $result['fees'][0]['description']);
        $this->assertEquals(5000, $result['fees'][0]['amount']);
    }

    public function test_build_get_fees_empty_input()
    {
        $result = ckpg_build_get_fees([]);

        $this->assertEmpty($result['discounts']);
        $this->assertEmpty($result['fees']);
    }

    public function test_build_get_fees_zero_amount_classified_as_positive()
    {
        $fees = [
            new class {
                public function get_total() { return 0; }
                public function get_name() { return 'Zero Fee'; }
            },
        ];

        $result = ckpg_build_get_fees($fees);

        // 0 >= 0 → positive side, but with amount 0
        $this->assertEmpty($result['discounts']);
        $this->assertCount(1, $result['fees']);
        $this->assertEquals(0, $result['fees'][0]['amount']);
    }

    public function test_build_get_fees_only_negative()
    {
        $fees = [
            new class {
                public function get_total() { return -200.00; }
                public function get_name() { return 'Big Discount'; }
            },
        ];

        $result = ckpg_build_get_fees($fees);

        $this->assertCount(1, $result['discounts']);
        $this->assertEquals(20000, $result['discounts'][0]['amount']);
        $this->assertEmpty($result['fees']);
    }

    // -------------------------------------------------------
    // ckpg_check_balance — verify balance equation with discount_lines
    // -------------------------------------------------------

    public function test_check_balance_with_discount_lines()
    {
        // Setup: items=50000, shipping=5000, discount=10000, tax=0
        // Expected total = 50000 + 5000 - 10000 = 45000
        $order = [
            'line_items'     => [['unit_price' => 50000, 'quantity' => 1]],
            'shipping_lines' => [['amount' => 5000]],
            'discount_lines' => [['amount' => 10000]],
            'tax_lines'      => [['amount' => 0, 'description' => 'Tax']],
        ];
        $total = 45000;

        $result = ckpg_check_balance($order, $total);

        // Balance should match — no adjustment needed
        $this->assertEquals(0, $result['tax_lines'][0]['amount']);
    }

    public function test_check_balance_adjusts_when_off()
    {
        // items=50000, shipping=5000, discount=10000, tax=1500
        // sum = 50000 + 5000 - 10000 + 1500 = 46500
        // total = 46600 → off by 100
        $order = [
            'line_items'     => [['unit_price' => 50000, 'quantity' => 1]],
            'shipping_lines' => [['amount' => 5000]],
            'discount_lines' => [['amount' => 10000]],
            'tax_lines'      => [['amount' => 1500, 'description' => 'IVA']],
        ];
        $total = 46600;

        $result = ckpg_check_balance($order, $total);

        // Tax should be adjusted by +100 to balance
        $this->assertEquals(1600, $result['tax_lines'][0]['amount']);
    }

    public function test_check_balance_with_dynamic_pricing_discount_line()
    {
        // Real scenario: regular_price=500*2=100000, discount=20000, shipping=5000
        // Net = 100000 + 5000 - 20000 = 85000
        $order = [
            'line_items'     => [['unit_price' => 50000, 'quantity' => 2]],
            'shipping_lines' => [['amount' => 5000]],
            'discount_lines' => [['amount' => 20000]],
            'tax_lines'      => [['amount' => 0, 'description' => 'Tax']],
        ];
        $total = 85000;

        $result = ckpg_check_balance($order, $total);

        // Should balance perfectly
        $this->assertEquals(0, $result['tax_lines'][0]['amount']);
    }

    // -------------------------------------------------------
    // ckpg_check_balance — rounding reconciliation border cases.
    // Semantics: undercount (charging too little) -> add to TAX;
    //            overcount  (charging too much)   -> round_adjustment DISCOUNT.
    // The reported tax is never reduced, and the order total always matches
    // $total exactly so the rounding error never reaches Conekta.
    // -------------------------------------------------------

    /**
     * Exact overcount scenario observed in staging (WC #7344): unit_price
     * 25991 * 3 = 77973 (+1¢ from line_subtotal/qty rounding) and tax 14889
     * (+1¢), so the lines sum to 107943 but the WooCommerce total is 107941.
     * The 2¢ overcount becomes a round_adjustment discount; tax is untouched.
     */
    public function test_check_balance_overcount_becomes_discount()
    {
        $order = [
            'line_items'     => [['unit_price' => 25991, 'quantity' => 3]], // 77973
            'shipping_lines' => [['amount' => 15081]],
            'discount_lines' => [],
            'tax_lines'      => [['amount' => 14889, 'description' => 'IVA GENERAL']],
        ];
        // Lines sum = 77973 + 15081 + 14889 = 107943; WC total = 107941.
        $result = ckpg_check_balance($order, 107941);

        // Tax keeps its true value; the 2¢ excess becomes a discount.
        $this->assertEquals(14889, $result['tax_lines'][0]['amount']);
        $this->assertCount(1, $result['discount_lines']);
        $this->assertEquals('round_adjustment', $result['discount_lines'][0]['code']);
        $this->assertEquals('campaign', $result['discount_lines'][0]['type']);
        $this->assertEquals(2, $result['discount_lines'][0]['amount']);
        $this->assertEquals(107941, $this->sumOrder($result));
    }

    public function test_check_balance_overcount_with_no_tax_line()
    {
        // Tax-exclusive cart with no tax, items overcount by 1¢.
        $order = [
            'line_items'     => [['unit_price' => 9734, 'quantity' => 3]], // 29202
            'shipping_lines' => [],
            'discount_lines' => [],
            'tax_lines'      => [],
        ];
        // Lines sum = 29202; WC total = 29201 (1¢ too much).
        $result = ckpg_check_balance($order, 29201);

        $this->assertEmpty($result['tax_lines']);
        $this->assertCount(1, $result['discount_lines']);
        $this->assertEquals('round_adjustment', $result['discount_lines'][0]['code']);
        $this->assertEquals(1, $result['discount_lines'][0]['amount']);
        $this->assertEquals(29201, $this->sumOrder($result));
    }

    public function test_check_balance_overcount_preserves_existing_discounts()
    {
        // A real coupon is already present; the round_adjustment is appended.
        $order = [
            'line_items'     => [['unit_price' => 25991, 'quantity' => 3]], // 77973
            'shipping_lines' => [],
            'discount_lines' => [['code' => 'VERANO', 'amount' => 5000, 'type' => 'coupon']],
            'tax_lines'      => [['amount' => 12476, 'description' => 'IVA']],
        ];
        // Lines sum = 77973 - 5000 + 12476 = 85449; WC total = 85447 (2¢ too much).
        $result = ckpg_check_balance($order, 85447);

        $this->assertCount(2, $result['discount_lines']);
        $this->assertEquals('VERANO', $result['discount_lines'][0]['code']); // untouched
        $this->assertEquals('round_adjustment', $result['discount_lines'][1]['code']);
        $this->assertEquals(2, $result['discount_lines'][1]['amount']);
        $this->assertEquals(12476, $result['tax_lines'][0]['amount']); // tax untouched
        $this->assertEquals(85447, $this->sumOrder($result));
    }

    public function test_check_balance_undercount_adds_to_tax()
    {
        $order = [
            'line_items'     => [['unit_price' => 10000, 'quantity' => 1]],
            'shipping_lines' => [],
            'discount_lines' => [],
            'tax_lines'      => [['amount' => 1600, 'description' => 'IVA']],
        ];
        // Lines sum = 11600; WC total = 11603 (we under-counted by 3¢).
        $result = ckpg_check_balance($order, 11603);

        $this->assertEquals(1603, $result['tax_lines'][0]['amount']);
        $this->assertEmpty($result['discount_lines']); // no discount on undercount
        $this->assertEquals(11603, $this->sumOrder($result));
    }

    public function test_check_balance_undercount_adds_tax_line_when_missing()
    {
        $order = [
            'line_items'     => [['unit_price' => 33333, 'quantity' => 3]], // 99999
            'shipping_lines' => [],
            'discount_lines' => [],
            'tax_lines'      => [],
        ];
        // Lines sum = 99999; WC total = 100000 (1¢ short, no tax line yet).
        $result = ckpg_check_balance($order, 100000);

        $this->assertCount(1, $result['tax_lines']);
        $this->assertEquals(1, $result['tax_lines'][0]['amount']);
        $this->assertEquals('Round Adjustment', $result['tax_lines'][0]['description']);
        $this->assertEquals(100000, $this->sumOrder($result));
    }

    public function test_check_balance_exact_total_no_adjustment()
    {
        $order = [
            'line_items'     => [['unit_price' => 10000, 'quantity' => 2]], // 20000
            'shipping_lines' => [['amount' => 5000]],
            'discount_lines' => [],
            'tax_lines'      => [['amount' => 4000, 'description' => 'IVA']],
        ];
        // Lines sum = 29000 == WC total → nothing to reconcile.
        $result = ckpg_check_balance($order, 29000);

        $this->assertEquals(4000, $result['tax_lines'][0]['amount']);
        $this->assertEmpty($result['discount_lines']);
        $this->assertEquals(29000, $this->sumOrder($result));
    }

    /** Recompute an order's net total the same way Conekta does. */
    private function sumOrder(array $order): int
    {
        $amount = 0;
        foreach ($order['line_items'] as $li)     { $amount += $li['unit_price'] * $li['quantity']; }
        foreach ($order['shipping_lines'] as $sl) { $amount += $sl['amount']; }
        foreach (($order['discount_lines'] ?? []) as $dl) { $amount -= $dl['amount']; }
        foreach ($order['tax_lines'] as $tl)      { $amount += $tl['amount']; }
        return $amount;
    }

    // =========================================================
    // conekta_gateway_helper.php — comprehensive function tests
    // =========================================================

    // -------------------------------------------------------
    // amount_validation
    // -------------------------------------------------------

    public function test_amount_validation_normal()
    {
        $this->assertEquals(10000, amount_validation(100.00));
        $this->assertEquals(50050, amount_validation(500.50));
    }

    public function test_amount_validation_rounds_correctly()
    {
        // 199.99 * 100 = 19999.0 → 19999
        $this->assertEquals(19999, amount_validation(199.99));
        // Float imprecision: 99.99 * 100 can be 9998.999...96 → round → 9999
        $this->assertEquals(9999, amount_validation(99.99));
        // 0.1 + 0.2 style edge: 33.33 * 100 = 3333.0 → 3333
        $this->assertEquals(3333, amount_validation(33.33));
    }

    public function test_amount_validation_zero()
    {
        $this->assertEquals(0, amount_validation(0));
        $this->assertEquals(0, amount_validation(0.00));
    }

    public function test_amount_validation_negative()
    {
        $this->assertEquals(-5000, amount_validation(-50.00));
    }

    public function test_amount_validation_small_decimals()
    {
        $this->assertEquals(1, amount_validation(0.01));
        $this->assertEquals(99, amount_validation(0.99));
    }

    public function test_amount_validation_large_amount()
    {
        $this->assertEquals(9999999, amount_validation(99999.99));
    }

    // -------------------------------------------------------
    // validate_total
    // -------------------------------------------------------

    public function test_validate_total_numeric_string()
    {
        $this->assertEquals(10000.0, validate_total('100.00'));
        $this->assertEquals(5000.0, validate_total('50'));
    }

    public function test_validate_total_integer()
    {
        $this->assertEquals(10000.0, validate_total(100));
    }

    public function test_validate_total_non_numeric_returns_as_is()
    {
        $this->assertEquals('abc', validate_total('abc'));
        $this->assertEquals('', validate_total(''));
    }

    public function test_validate_total_zero()
    {
        $this->assertEquals(0.0, validate_total('0'));
        $this->assertEquals(0.0, validate_total(0));
    }

    // -------------------------------------------------------
    // item_name_validation
    // -------------------------------------------------------

    public function test_item_name_validation_normal()
    {
        $this->assertEquals('Producto de prueba', item_name_validation('Producto de prueba'));
    }

    public function test_item_name_validation_empty()
    {
        $this->assertEquals('', item_name_validation(''));
    }

    public function test_item_name_validation_default()
    {
        $this->assertEquals('', item_name_validation());
    }

    public function test_item_name_validation_passes_through_sanitize()
    {
        // sanitize_text_field in real WP strips tags; stub is pass-through.
        // This test verifies the function delegates to sanitize_text_field.
        $result = item_name_validation('Product <Special>');
        $this->assertIsString($result);
        $this->assertNotEmpty($result);
    }

    // -------------------------------------------------------
    // post_code_validation
    // -------------------------------------------------------

    public function test_post_code_validation_five_chars()
    {
        $this->assertEquals('06600', post_code_validation('06600'));
    }

    public function test_post_code_validation_truncates_long()
    {
        $this->assertEquals('06600', post_code_validation('066001'));
        $this->assertEquals('11010', post_code_validation('11010999'));
    }

    public function test_post_code_validation_short_unchanged()
    {
        $this->assertEquals('123', post_code_validation('123'));
        $this->assertEquals('1', post_code_validation('1'));
    }

    public function test_post_code_validation_empty()
    {
        $this->assertEquals('', post_code_validation(''));
        $this->assertEquals('', post_code_validation());
    }

    // -------------------------------------------------------
    // int_validation
    // -------------------------------------------------------

    public function test_int_validation_numeric_string()
    {
        $this->assertEquals(123, int_validation('123'));
    }

    public function test_int_validation_integer()
    {
        $this->assertEquals(456, int_validation(456));
    }

    public function test_int_validation_float_truncates()
    {
        $this->assertEquals(12, int_validation('12.9'));
    }

    public function test_int_validation_non_numeric_returns_as_is()
    {
        $this->assertEquals('abc', int_validation('abc'));
        $this->assertEquals('', int_validation(''));
    }

    public function test_int_validation_zero()
    {
        $this->assertEquals(0, int_validation('0'));
        $this->assertEquals(0, int_validation(0));
    }

    // -------------------------------------------------------
    // get_expired_at / get_expired_at_minutes
    // -------------------------------------------------------

    public function test_get_expired_at_future_timestamp()
    {
        $now = time();
        $result = get_expired_at(1);

        // Should be roughly 1 day ahead (allow ±2 hours for timezone)
        $this->assertGreaterThan($now, $result);
        $this->assertLessThan($now + 86400 + 7200, $result);
    }

    public function test_get_expired_at_30_days()
    {
        $now = time();
        $result = get_expired_at(30);

        $this->assertGreaterThan($now + (29 * 86400), $result);
        $this->assertLessThan($now + (31 * 86400), $result);
    }

    public function test_get_expired_at_minutes_10()
    {
        $now = time();
        $result = get_expired_at_minutes(10);

        // Should be 10 minutes ahead (±10 seconds tolerance)
        $expected = $now + 600;
        $this->assertGreaterThanOrEqual($expected - 10, $result);
        $this->assertLessThanOrEqual($expected + 10, $result);
    }

    public function test_get_expired_at_minutes_1440()
    {
        $now = time();
        $result = get_expired_at_minutes(1440);

        $expected = $now + 86400;
        $this->assertGreaterThanOrEqual($expected - 10, $result);
        $this->assertLessThanOrEqual($expected + 10, $result);
    }

    // -------------------------------------------------------
    // ckpg_build_order_metadata
    // -------------------------------------------------------

    public function test_build_order_metadata_basic()
    {
        $data = [
            'order_id'               => 123,
            'plugin_conekta_version' => '5.4.12',
            'woocommerce_version'    => '9.0.0',
            'payment_method'         => 'WC_Conekta_Gateway',
        ];

        $result = ckpg_build_order_metadata($data);

        $this->assertEquals(123, $result['reference_id']);
        $this->assertEquals('5.4.12', $result['plugin_conekta_version']);
        $this->assertEquals('woocommerce', $result['plugin']);
        $this->assertEquals('9.0.0', $result['woocommerce_version']);
        $this->assertEquals('WC_Conekta_Gateway', $result['payment_method']);
        $this->assertArrayNotHasKey('customer_message', $result);
    }

    public function test_build_order_metadata_includes_checkout_type()
    {
        // Every payment method now records blocks-vs-classic. Outside a REST
        // (Store API) request the detector reports 'classic'.
        $data = [
            'order_id'               => 123,
            'plugin_conekta_version' => '6.0.7',
            'woocommerce_version'    => '9.0.0',
            'payment_method'         => 'WC_Conekta_Cash_Gateway',
        ];

        $result = ckpg_build_order_metadata($data);

        $this->assertArrayHasKey('woocommerce_checkout_type', $result);
        $this->assertEquals('classic', $result['woocommerce_checkout_type']);
    }

    public function test_build_order_metadata_checkout_type_can_be_overridden()
    {
        $data = [
            'order_id'                  => 123,
            'plugin_conekta_version'    => '6.0.7',
            'woocommerce_version'       => '9.0.0',
            'payment_method'            => 'WC_Conekta_Cash_Gateway',
            'woocommerce_checkout_type' => 'blocks',
        ];

        $result = ckpg_build_order_metadata($data);

        $this->assertEquals('blocks', $result['woocommerce_checkout_type']);
    }

    public function test_detect_checkout_type_defaults_to_classic_without_rest()
    {
        // No REST_REQUEST in the PHPUnit CLI context -> classic.
        $this->assertSame('classic', ckpg_detect_checkout_type());
    }

    /**
     * Cash/SPEI/BNPL/pay-by-bank mirror the card gateway: the WooCommerce user
     * behind the order travels as woocommerce_customer_id, and guests (id 0)
     * get no key at all.
     */
    public function test_build_order_metadata_includes_customer_id_only_when_a_user_exists()
    {
        $base = [
            'order_id'               => 123,
            'plugin_conekta_version' => '6.2.0',
            'woocommerce_version'    => '9.0.0',
            'payment_method'         => 'WC_Conekta_Cash_Gateway',
        ];

        $result = ckpg_build_order_metadata($base + ['customer_id' => 13385]);
        $this->assertSame('13385', $result['woocommerce_customer_id']);

        $result = ckpg_build_order_metadata($base + ['customer_id' => 0]);
        $this->assertArrayNotHasKey('woocommerce_customer_id', $result);

        // Callers that never learned the new key keep working unchanged.
        $result = ckpg_build_order_metadata($base);
        $this->assertArrayNotHasKey('woocommerce_customer_id', $result);
    }

    public function test_build_order_metadata_with_customer_message()
    {
        $data = [
            'order_id'               => 456,
            'plugin_conekta_version' => '5.4.12',
            'woocommerce_version'    => '9.0.0',
            'payment_method'         => 'WC_Conekta_Gateway',
            'customer_message'       => 'Entregar por la tarde',
        ];

        $result = ckpg_build_order_metadata($data);

        $this->assertArrayHasKey('customer_message', $result);
        $this->assertEquals('Entregar por la tarde', $result['customer_message']);
    }

    public function test_build_order_metadata_empty_customer_message_excluded()
    {
        $data = [
            'order_id'               => 789,
            'plugin_conekta_version' => '5.4.12',
            'woocommerce_version'    => '9.0.0',
            'payment_method'         => 'WC_Conekta_Gateway',
            'customer_message'       => '',
        ];

        $result = ckpg_build_order_metadata($data);

        $this->assertArrayNotHasKey('customer_message', $result);
    }

    // -------------------------------------------------------
    // ckpg_build_tax_lines
    // -------------------------------------------------------

    public function test_build_tax_lines_single_tax()
    {
        $taxes = [
            ['tax_amount' => 16.00, 'label' => 'IVA'],
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertCount(1, $result);
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals(1600, $result[0]['amount']);
    }

    public function test_build_tax_lines_with_shipping_tax()
    {
        $taxes = [
            ['tax_amount' => 16.00, 'label' => 'IVA', 'shipping_tax_amount' => 2.40],
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertCount(2, $result);
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals(1600, $result[0]['amount']);
        $this->assertEquals('Shipping tax', $result[1]['description']);
        $this->assertEquals(240, $result[1]['amount']);
    }

    public function test_build_tax_lines_empty()
    {
        $this->assertEmpty(ckpg_build_tax_lines([]));
    }

    public function test_build_tax_lines_multiple()
    {
        $taxes = [
            ['tax_amount' => 16.00, 'label' => 'IVA'],
            ['tax_amount' => 3.00, 'label' => 'IEPS'],
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertCount(2, $result);
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals('IEPS', $result[1]['description']);
        $this->assertEquals(300, $result[1]['amount']);
    }

    public function test_build_tax_lines_zero_amount_is_omitted()
    {
        // Zero-amount taxes should NOT be sent to Conekta.
        $taxes = [
            ['tax_amount' => 0, 'label' => 'Exempt'],
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertEmpty($result, 'Zero-amount tax should be omitted from tax_lines');
    }

    public function test_build_tax_lines_zero_items_with_nonzero_shipping_emits_only_shipping()
    {
        $taxes = [
            new WC_Order_Item_Tax([
                'label'              => 'IVA',
                'tax_total'          => 0,
                'shipping_tax_total' => 2.40,
            ]),
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertCount(1, $result);
        $this->assertEquals('Shipping tax', $result[0]['description']);
        $this->assertEquals(240, $result[0]['amount']);
    }

    // -------------------------------------------------------
    // BE-839: ckpg_build_tax_lines must accept real WC_Order_Item_Tax objects
    // -------------------------------------------------------

    /**
     * Real WooCommerce >= 3.0 returns WC_Order_Item_Tax objects from
     * $order->get_taxes(). Those objects expose `tax_total`/`shipping_tax_total`
     * via ArrayAccess — NOT the legacy `tax_amount`/`shipping_tax_amount` keys.
     */
    public function test_build_tax_lines_reads_tax_total_from_wc_order_item_tax()
    {
        $taxes = [
            new WC_Order_Item_Tax([
                'label'     => 'IVA',
                'tax_total' => 16.00,
            ]),
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertCount(1, $result);
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals(1600, $result[0]['amount'], 'IVA over items must be 1600 cents, not 0');
    }

    public function test_build_tax_lines_reads_shipping_tax_total_from_wc_order_item_tax()
    {
        $taxes = [
            new WC_Order_Item_Tax([
                'label'              => 'IVA',
                'tax_total'          => 16.00,
                'shipping_tax_total' => 2.40,
            ]),
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertCount(2, $result);
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals(1600, $result[0]['amount']);
        $this->assertEquals('Shipping tax', $result[1]['description']);
        $this->assertEquals(240, $result[1]['amount'], 'Shipping IVA must be 240 cents, not 0');
    }

    public function test_build_tax_lines_omits_zero_shipping_tax_from_object()
    {
        // A WC_Order_Item_Tax always exposes shipping_tax_total (defaults to 0).
        // We should NOT emit a "Shipping tax" line when the value is 0.
        $taxes = [
            new WC_Order_Item_Tax([
                'label'              => 'IVA',
                'tax_total'          => 16.00,
                'shipping_tax_total' => 0,
            ]),
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertCount(1, $result, 'Zero shipping_tax_total should not produce a Shipping tax line');
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals(1600, $result[0]['amount']);
    }

    public function test_build_tax_lines_multiple_real_objects()
    {
        $taxes = [
            new WC_Order_Item_Tax([
                'label'              => 'IVA',
                'tax_total'          => 16.00,
                'shipping_tax_total' => 2.40,
            ]),
            new WC_Order_Item_Tax([
                'label'     => 'IEPS',
                'tax_total' => 3.00,
            ]),
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertCount(3, $result); // IVA + Shipping tax + IEPS
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals(1600, $result[0]['amount']);
        $this->assertEquals('Shipping tax', $result[1]['description']);
        $this->assertEquals(240, $result[1]['amount']);
        $this->assertEquals('IEPS', $result[2]['description']);
        $this->assertEquals(300, $result[2]['amount']);
    }

    /**
     * End-to-end: $order->get_taxes() returns WC_Order_Item_Tax objects and the
     * resulting tax_lines must carry the correct IVA amount, NOT 0.
     */
    public function test_order_taxes_pipeline_reports_iva_for_items_and_shipping()
    {
        $order = new WC_Order(700);
        $order->set_taxes([
            new WC_Order_Item_Tax([
                'label'              => 'IVA',
                'tax_total'          => 80.00,   // IVA over items
                'shipping_tax_total' => 16.00,   // IVA over shipping
            ]),
        ]);

        $tax_lines = ckpg_build_tax_lines($order->get_taxes());

        $this->assertCount(2, $tax_lines);
        $this->assertEquals('IVA', $tax_lines[0]['description']);
        $this->assertEquals(8000, $tax_lines[0]['amount']);
        $this->assertEquals('Shipping tax', $tax_lines[1]['description']);
        $this->assertEquals(1600, $tax_lines[1]['amount']);
    }

    public function test_build_tax_lines_with_zero_shipping_tax()
    {
        // shipping_tax_amount === 0 should NOT emit a "Shipping tax" line.
        $taxes = [
            ['tax_amount' => 16.00, 'label' => 'IVA', 'shipping_tax_amount' => 0],
        ];

        $result = ckpg_build_tax_lines($taxes);

        $this->assertCount(1, $result);
        $this->assertEquals('IVA', $result[0]['description']);
    }

    // -------------------------------------------------------
    // ckpg_build_tax_lines_from_cart
    // -------------------------------------------------------

    public function test_build_tax_lines_from_cart_single_rate()
    {
        $cart = WC_Cart_Test_Helper::create()
            ->withTaxTotal('iva-16', 'IVA', 16.00);

        $result = ckpg_build_tax_lines_from_cart($cart);

        $this->assertCount(1, $result);
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals(1600, $result[0]['amount']);
    }

    public function test_build_tax_lines_from_cart_multi_rate()
    {
        $cart = WC_Cart_Test_Helper::create()
            ->withTaxTotal('iva-16', 'IVA', 16.00)
            ->withTaxTotal('ieps', 'IEPS', 3.00);

        $result = ckpg_build_tax_lines_from_cart($cart);

        $this->assertCount(2, $result);
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals(1600, $result[0]['amount']);
        $this->assertEquals('IEPS', $result[1]['description']);
        $this->assertEquals(300, $result[1]['amount']);
    }

    public function test_build_tax_lines_from_cart_with_shipping_tax()
    {
        $cart = WC_Cart_Test_Helper::create()
            ->withTaxTotal('iva-16', 'IVA', 16.00, 2.40);

        $result = ckpg_build_tax_lines_from_cart($cart);

        $this->assertCount(2, $result);
        $this->assertEquals('IVA', $result[0]['description']);
        $this->assertEquals(1600, $result[0]['amount']);
        $this->assertEquals('Shipping tax', $result[1]['description']);
        $this->assertEquals(240, $result[1]['amount']);
    }

    public function test_build_tax_lines_from_cart_zero_shipping_tax_guarded()
    {
        $cart = WC_Cart_Test_Helper::create()
            ->withTaxTotal('iva-16', 'IVA', 16.00, 0.0);

        $result = ckpg_build_tax_lines_from_cart($cart);

        $this->assertCount(1, $result);
        $this->assertEquals('IVA', $result[0]['description']);
    }

    public function test_build_tax_lines_from_cart_empty_returns_empty()
    {
        $cart = WC_Cart_Test_Helper::create();

        $this->assertEmpty(ckpg_build_tax_lines_from_cart($cart));
    }

    public function test_build_tax_lines_from_cart_null_cart_returns_empty()
    {
        $this->assertEmpty(ckpg_build_tax_lines_from_cart(null));
    }

    // -------------------------------------------------------
    // ckpg_build_shipping_lines
    // -------------------------------------------------------

    public function test_build_shipping_lines_with_data()
    {
        $data = [
            'shipping_lines' => [
                ['amount' => 5000, 'carrier' => 'DHL', 'method' => 'express'],
            ],
        ];

        $result = ckpg_build_shipping_lines($data);

        $this->assertCount(1, $result);
        $this->assertEquals(5000, $result[0]['amount']);
        $this->assertEquals('DHL', $result[0]['carrier']);
    }

    public function test_build_shipping_lines_empty()
    {
        $this->assertEmpty(ckpg_build_shipping_lines([]));
        $this->assertEmpty(ckpg_build_shipping_lines(['shipping_lines' => []]));
    }

    // -------------------------------------------------------
    // ckpg_build_cart_shipping_lines — order-first (card) path.
    // Conekta requires shipping_lines whenever shipping_contact is sent, and
    // the card checkout always sends shipping_contact, so a free-shipping
    // cart must still produce one line (amount 0) instead of [].
    // -------------------------------------------------------

    public function test_cart_shipping_lines_free_shipping_keeps_method_label_at_amount_zero()
    {
        // Free shipping / local pickup: amount 0 but the merchant must still see
        // WHICH method was chosen on the Conekta order.
        $this->assertSame(
            [['amount' => 0, 'carrier' => 'Envío gratuito', 'method' => 'Envío gratuito']],
            ckpg_build_cart_shipping_lines(0, 'Envío gratuito')
        );
        $this->assertSame(
            [['amount' => 0, 'carrier' => 'Recoger en tienda', 'method' => 'Recoger en tienda']],
            ckpg_build_cart_shipping_lines(0, ' Recoger en tienda ')
        );
    }

    public function test_cart_shipping_lines_no_method_chosen_still_sends_amount_zero()
    {
        $this->assertSame([['amount' => 0]], ckpg_build_cart_shipping_lines(0));
        $this->assertSame([['amount' => 0]], ckpg_build_cart_shipping_lines(0, ''));
    }

    public function test_cart_shipping_lines_negative_amount_is_clamped_to_zero()
    {
        $this->assertSame([['amount' => 0, 'carrier' => 'x', 'method' => 'x']], ckpg_build_cart_shipping_lines(-5, 'x'));
        $this->assertSame([['amount' => 0]], ckpg_build_cart_shipping_lines(-5));
    }

    public function test_cart_shipping_lines_paid_shipping_keeps_carrier_and_method()
    {
        $result = ckpg_build_cart_shipping_lines(15000, 'Envío express');

        $this->assertSame([[
            'amount'  => 15000,
            'carrier' => 'Envío express',
            'method'  => 'Envío express',
        ]], $result);
    }

    public function test_cart_shipping_lines_paid_shipping_without_label_sends_amount_only()
    {
        $this->assertSame([['amount' => 9900]], ckpg_build_cart_shipping_lines(9900, '  '));
    }

    public function test_cart_shipping_lines_amount_zero_balances_with_check_balance()
    {
        // The free-shipping line must be neutral for the total reconciliation.
        $order = [
            'line_items'     => [['unit_price' => 118800, 'quantity' => 1]],
            'shipping_lines' => ckpg_build_cart_shipping_lines(0, 'Envío gratuito'),
            'discount_lines' => [],
            'tax_lines'      => [['amount' => 19008, 'description' => 'IVA']],
        ];

        $result = ckpg_check_balance($order, 137808);

        $this->assertEquals(19008, $result['tax_lines'][0]['amount']);
        $this->assertEmpty($result['discount_lines']);
    }

    // -------------------------------------------------------
    // ckpg_build_shipping_contact
    // -------------------------------------------------------

    public function test_build_shipping_contact_with_data()
    {
        $data = [
            'shipping_contact' => [
                'phone'    => '5555555555',
                'receiver' => 'John Doe',
                'address'  => ['street1' => 'Calle 1'],
            ],
        ];

        $result = ckpg_build_shipping_contact($data);

        $this->assertEquals('John Doe', $result['receiver']);
        $this->assertTrue($result['metadata']['soft_validations']);
    }

    public function test_build_shipping_contact_empty()
    {
        $this->assertEmpty(ckpg_build_shipping_contact([]));
        $this->assertEmpty(ckpg_build_shipping_contact(['other' => 'data']));
    }

    // -------------------------------------------------------
    // ckpg_pad_street1 — guards Conekta's street1.too_short (422)
    // -------------------------------------------------------

    public function test_pad_street1_left_pads_short_values_to_five()
    {
        // Conekta rejects street1 shorter than its minimum; left-pad with '-'.
        $this->assertSame('-----', ckpg_pad_street1(''));       // empty -> all dashes
        $this->assertSame('----5', ckpg_pad_street1('5'));      // single char
        $this->assertSame('--abc', ckpg_pad_street1('abc'));    // 3 chars
        $this->assertSame('-----', ckpg_pad_street1('   '));    // whitespace-only trims to empty
    }

    public function test_pad_street1_leaves_long_enough_values_untouched()
    {
        $this->assertSame('Calle', ckpg_pad_street1('Calle'));                  // exactly 5
        $this->assertSame('Av Reforma 100', ckpg_pad_street1('Av Reforma 100')); // longer
        $this->assertSame('Calle 5', ckpg_pad_street1('  Calle 5  '));          // trimmed, still >= 5
    }

    // -------------------------------------------------------
    // ckpg_default_if_blank — guards Conekta's city.invalid (422).
    // city (unlike street1) rejects dashes, so blanks fall back to "default".
    // -------------------------------------------------------

    public function test_default_if_blank_falls_back_on_blank()
    {
        $this->assertSame('default', ckpg_default_if_blank(''));      // empty
        $this->assertSame('default', ckpg_default_if_blank('   '));   // whitespace-only
    }

    public function test_default_if_blank_keeps_real_values_trimmed()
    {
        $this->assertSame('CDMX', ckpg_default_if_blank('CDMX'));
        $this->assertSame('Ciudad de Mexico', ckpg_default_if_blank('  Ciudad de Mexico  '));
    }

    // -------------------------------------------------------
    // ckpg_build_customer_info
    // -------------------------------------------------------

    public function test_build_customer_info_adds_metadata()
    {
        $data = [
            'customer_info' => [
                'name'  => 'John Doe',
                'phone' => '5555555555',
                'email' => 'john@example.com',
            ],
        ];

        $result = ckpg_build_customer_info($data);

        $this->assertEquals('John Doe', $result['name']);
        $this->assertEquals('john@example.com', $result['email']);
        $this->assertTrue($result['metadata']['soft_validations']);
    }

    // -------------------------------------------------------
    // ckpg_build_discount_lines (the helper function, not the cart one)
    // -------------------------------------------------------

    public function test_build_discount_lines_from_data()
    {
        $data = [
            'discount_lines' => [
                ['code' => 'PROMO', 'amount' => 5000],
                ['code' => 'VIP', 'amount' => 2000],
            ],
        ];

        $result = ckpg_build_discount_lines($data);

        $this->assertCount(2, $result);
        $this->assertEquals('PROMO', $result[0]['code']);
        $this->assertEquals(5000, $result[0]['amount']);
        $this->assertEquals('coupon', $result[0]['type']);
        $this->assertEquals('VIP', $result[1]['code']);
    }

    public function test_build_discount_lines_empty_data()
    {
        $this->assertEmpty(ckpg_build_discount_lines([]));
        $this->assertEmpty(ckpg_build_discount_lines(['discount_lines' => []]));
    }

    public function test_build_discount_lines_preserves_type()
    {
        $data = [
            'discount_lines' => [
                ['code' => 'CUPON10', 'amount' => 1000, 'type' => 'coupon'],
                ['code' => 'dynamic_pricing', 'amount' => 5000, 'type' => 'campaign'],
            ],
        ];

        $result = ckpg_build_discount_lines($data);

        $this->assertEquals('coupon', $result[0]['type']);
        $this->assertEquals('campaign', $result[1]['type'], 'campaign type must not be overridden to coupon');
    }

    public function test_build_discount_lines_defaults_to_coupon_when_type_missing()
    {
        $data = [
            'discount_lines' => [
                ['code' => 'OLD_FORMAT', 'amount' => 2000],
            ],
        ];

        $result = ckpg_build_discount_lines($data);

        $this->assertEquals('coupon', $result[0]['type']);
    }

    // -------------------------------------------------------
    // ckpg_build_line_items — unit_price calculation
    // -------------------------------------------------------

    public function test_build_line_items_unit_price_calculation()
    {
        // line_subtotal=1000, qty=2 → per unit = 1000/2 = 500
        // unit_price = (500 * 1000) / 10 = 50000 ... wait
        // Actually: sub_total = 1000 * 1000 = 1000000; / 2 = 500000; / 10 = 50000
        $items = [[
            'line_subtotal' => 1000.00,
            'qty'           => 2,
            'product_id'    => 99,
            'name'          => 'Widget',
            'variation_id'  => 0,
        ]];

        $line_items = ckpg_build_line_items($items, '5.4.12');

        $this->assertEquals(50000, $line_items[0]['unit_price']); // 500 MXN in cents
        $this->assertEquals(2, $line_items[0]['quantity']);
        $this->assertEquals('Widget', $line_items[0]['name']);
    }

    public function test_build_line_items_single_quantity()
    {
        $items = [[
            'line_subtotal' => 299.99,
            'qty'           => 1,
            'product_id'    => 99,
            'name'          => 'Single',
            'variation_id'  => 0,
        ]];

        $line_items = ckpg_build_line_items($items, '5.4.12');

        // 299.99 * 1000 / 1 / 10 = 29999
        $this->assertEquals(29999, $line_items[0]['unit_price']);
    }

    public function test_build_line_items_includes_tags_and_metadata()
    {
        $items = [[
            'line_subtotal' => 100.00,
            'qty'           => 1,
            'product_id'    => 99,
            'name'          => 'Tagged',
            'variation_id'  => 0,
        ]];

        $line_items = ckpg_build_line_items($items, '5.4.12');

        $this->assertContains('WooCommerce', $line_items[0]['tags']);
        $this->assertContains('Conekta 5.4.12', $line_items[0]['tags']);
        $this->assertTrue($line_items[0]['metadata']['soft_validations']);
    }

    public function test_build_line_items_empty_items()
    {
        $this->assertEmpty(ckpg_build_line_items([], '5.4.12'));
    }

    public function test_build_line_items_description_fallback()
    {
        $items = [[
            'line_subtotal' => 100.00,
            'qty'           => 1,
            'product_id'    => 99,
            'name'          => 'No Desc',
            'variation_id'  => 0,
        ]];

        $line_items = ckpg_build_line_items($items, '5.4.12');

        // WC_Product stub returns '' for description → fallback 'no description'
        $this->assertEquals('no description', $line_items[0]['description']);
    }

    // -------------------------------------------------------
    // ckpg_get_request_data — edge cases
    // -------------------------------------------------------

    public function test_get_request_data_null_order_returns_false()
    {
        $this->assertFalse(ckpg_get_request_data(null));
    }

    public function test_get_request_data_basic_order()
    {
        $order = new WC_Order(100);

        $data = ckpg_get_request_data($order);

        $this->assertEquals(100, $data['order_id']);
        $this->assertEquals(10000.0, $data['amount']); // 100.00 * 100
        $this->assertEquals('MXN', $data['currency']);
        $this->assertEquals('John Doe', $data['customer_info']['name']);
        $this->assertEquals('john@example.com', $data['customer_info']['email']);
        $this->assertEquals('+5215555555555', $data['customer_info']['phone']);
    }

    public function test_get_request_data_has_shipping_lines()
    {
        $order = new WC_Order(101);
        $data = ckpg_get_request_data($order);

        // Stub order: shipping_method 'flat_rate' with shipping_total 0.00 —
        // amount 0 but the method label is kept, same as the card path.
        $this->assertSame([['amount' => 0, 'carrier' => 'flat_rate', 'method' => 'flat_rate']], $data['shipping_lines']);
    }

    public function test_get_request_data_has_shipping_contact()
    {
        $order = new WC_Order(102);
        $data = ckpg_get_request_data($order);

        // Stub has address_1 and postcode, so shipping_contact should be present
        $this->assertArrayHasKey('shipping_contact', $data);
        $this->assertEquals('John Doe', $data['shipping_contact']['receiver']);
        $this->assertEquals('CDMX', $data['shipping_contact']['address']['city']);
    }

    public function test_get_request_data_with_coupons()
    {
        $order = new WC_Order(103);
        $order->set_coupons([
            ['name' => 'TEST10', 'type' => 'percent', 'discount_amount' => 10.00],
        ]);

        $data = ckpg_get_request_data($order);

        $this->assertArrayHasKey('discount_lines', $data);
        $this->assertCount(1, $data['discount_lines']);
        $this->assertEquals('TEST10', $data['discount_lines'][0]['code']);
        $this->assertEquals(1000, $data['discount_lines'][0]['amount']);
    }

    public function test_get_request_data_without_coupons_no_discount_key()
    {
        $order = new WC_Order(104);

        $data = ckpg_get_request_data($order);

        $this->assertArrayNotHasKey('discount_lines', $data);
    }

    public function test_get_request_data_description_contains_email()
    {
        $order = new WC_Order(105);
        $data = ckpg_get_request_data($order);

        $this->assertStringContainsString('john@example.com', $data['description']);
    }

    // -------------------------------------------------------
    // ckpg_check_balance — additional edge cases
    // -------------------------------------------------------

    public function test_check_balance_exact_no_adjustment()
    {
        $order = [
            'line_items'     => [['unit_price' => 10000, 'quantity' => 1]],
            'shipping_lines' => [['amount' => 0]],
            'discount_lines' => [],
            'tax_lines'      => [['amount' => 1600, 'description' => 'IVA']],
        ];

        $result = ckpg_check_balance($order, 11600);

        $this->assertEquals(1600, $result['tax_lines'][0]['amount']);
    }

    public function test_check_balance_multiple_items()
    {
        $order = [
            'line_items'     => [
                ['unit_price' => 10000, 'quantity' => 2],
                ['unit_price' => 5000, 'quantity' => 1],
            ],
            'shipping_lines' => [['amount' => 3000]],
            'discount_lines' => [['amount' => 2000]],
            'tax_lines'      => [['amount' => 0, 'description' => 'Tax']],
        ];
        // 20000 + 5000 + 3000 - 2000 + 0 = 26000
        $result = ckpg_check_balance($order, 26000);

        $this->assertEquals(0, $result['tax_lines'][0]['amount']);
    }

    public function test_check_balance_adds_round_adjustment_description()
    {
        $order = [
            'line_items'     => [['unit_price' => 10000, 'quantity' => 1]],
            'shipping_lines' => [['amount' => 0]],
            'discount_lines' => [],
            'tax_lines'      => [['amount' => 0, 'description' => '']], // empty description
        ];

        // total=10001 but sum=10000 → adjustment=1, description should be set
        $result = ckpg_check_balance($order, 10001);

        $this->assertEquals(1, $result['tax_lines'][0]['amount']);
        $this->assertEquals('Round Adjustment', $result['tax_lines'][0]['description']);
    }

    public function test_check_balance_preserves_existing_description()
    {
        $order = [
            'line_items'     => [['unit_price' => 10000, 'quantity' => 1]],
            'shipping_lines' => [['amount' => 0]],
            'discount_lines' => [],
            'tax_lines'      => [['amount' => 1500, 'description' => 'IVA']],
        ];

        $result = ckpg_check_balance($order, 11600);

        // Adjusted by 100, but description 'IVA' should remain
        $this->assertEquals(1600, $result['tax_lines'][0]['amount']);
        $this->assertEquals('IVA', $result['tax_lines'][0]['description']);
    }

    public function test_check_balance_appends_when_tax_lines_empty()
    {
        // sum = 10000, total = 10001 → synthesize a tax_line for the 1-cent diff.
        $order = [
            'line_items'     => [['unit_price' => 10000, 'quantity' => 1]],
            'shipping_lines' => [],
            'discount_lines' => [],
            'tax_lines'      => [],
        ];

        $result = ckpg_check_balance($order, 10001);

        $this->assertCount(1, $result['tax_lines']);
        $this->assertEquals(1, $result['tax_lines'][0]['amount']);
        $this->assertEquals('Round Adjustment', $result['tax_lines'][0]['description']);
    }

    // -------------------------------------------------------
    // Critical #1: Double-counting test — full REST API discount pipeline
    // -------------------------------------------------------

    /**
     * A product on sale no longer produces a dynamic_pricing discount line:
     * the line item carries the effective price and discount_lines stays empty.
     */
    public function test_rest_api_pipeline_sale_produces_no_dynamic_pricing()
    {
        // Setup: product with regular_price=500, effective=400
        $this->registerProduct(10, 500.00);

        $items = [[
            'line_subtotal' => 800.00, // 400 * 2
            'qty'           => 2,
            'product_id'    => 10,
            'name'          => 'Discounted Product',
            'variation_id'  => 0,
        ]];

        // No coupons, no fees.
        $data = ['discount_lines' => []];
        $fees = [];

        $fees_formatted = ckpg_build_get_fees($fees);
        $discounts_data = $fees_formatted['discounts'];
        $discount_lines = ckpg_build_discount_lines($data);
        $discount_lines = array_merge($discount_lines, $discounts_data);

        $price_level_discount = 0;
        $line_items = ckpg_build_line_items($items, '5.4.12', $price_level_discount);
        ckpg_add_price_level_discount($discount_lines, $price_level_discount);

        // No dynamic_pricing is generated; the line item carries the effective price.
        $this->assertEquals(0, $price_level_discount);
        $dynamic_entries = array_filter($discount_lines, fn($d) => ($d['code'] ?? '') === 'dynamic_pricing');
        $this->assertCount(0, $dynamic_entries, 'No dynamic_pricing discount should be produced');
        $this->assertEmpty($discount_lines);
        $this->assertEquals(40000, $line_items[0]['unit_price']); // effective 400
    }

    /**
     * A negative fee (real cart-level discount) still becomes a discount_line.
     * Price-level markdowns no longer add a separate dynamic_pricing entry.
     */
    public function test_rest_api_pipeline_negative_fee_still_discounted()
    {
        $this->registerProduct(10, 500.00);

        $items = [[
            'line_subtotal' => 800.00,
            'qty'           => 2,
            'product_id'    => 10,
            'name'          => 'Product',
            'variation_id'  => 0,
        ]];

        $data = ['discount_lines' => []];

        // Negative fee (e.g. a cart discount) — a real discount, kept.
        $fees = [
            new class {
                public function get_total() { return -50.00; }
                public function get_name() { return 'Cart Discount'; }
            },
        ];

        $fees_formatted = ckpg_build_get_fees($fees);
        $discounts_data = $fees_formatted['discounts'];
        $discount_lines = ckpg_build_discount_lines($data);
        $discount_lines = array_merge($discount_lines, $discounts_data);

        $price_level_discount = 0;
        $line_items = ckpg_build_line_items($items, '5.4.12', $price_level_discount);
        ckpg_add_price_level_discount($discount_lines, $price_level_discount);

        // Only the fee discount appears — no dynamic_pricing.
        $this->assertCount(1, $discount_lines);
        $this->assertEquals('Cart Discount', $discount_lines[0]['code']);
        $this->assertEquals(5000, $discount_lines[0]['amount']);
        $this->assertEquals(0, $price_level_discount);
    }

    /**
     * Worst-case scenario: $data['discount_lines'] already contains a
     * 'dynamic_pricing' entry AND ckpg_build_line_items detects the same.
     * The guard in ckpg_add_price_level_discount() must prevent duplication.
     */
    public function test_rest_api_pipeline_guard_prevents_double_counting()
    {
        $this->registerProduct(10, 500.00);

        $items = [[
            'line_subtotal' => 800.00,
            'qty'           => 2,
            'product_id'    => 10,
            'name'          => 'Product',
            'variation_id'  => 0,
        ]];

        // $data already has dynamic_pricing (e.g. from another code path)
        $data = [
            'discount_lines' => [
                ['code' => 'dynamic_pricing', 'amount' => 20000, 'type' => 'campaign'],
            ],
        ];

        $fees = [];

        // === REST API pipeline (now using the guard) ===
        $fees_formatted = ckpg_build_get_fees($fees);
        $discounts_data = $fees_formatted['discounts'];
        $discount_lines = ckpg_build_discount_lines($data);
        $discount_lines = array_merge($discount_lines, $discounts_data);

        $price_level_discount = 0;
        $line_items = ckpg_build_line_items($items, '5.4.12', $price_level_discount);
        ckpg_add_price_level_discount($discount_lines, $price_level_discount);

        // Guard must prevent the second entry
        $dynamic_entries = array_filter($discount_lines, fn($d) => $d['code'] === 'dynamic_pricing');
        $this->assertCount(1, $dynamic_entries, 'Guard should prevent duplicate dynamic_pricing');
        $this->assertEquals(20000, array_values($dynamic_entries)[0]['amount']);
    }

    // -------------------------------------------------------
    // wallets_enabled → allowed_payment_methods
    // -------------------------------------------------------

    /**
     * @return object stand-in for a WC_Payment_Gateway with custom settings
     */
    private function gatewayWithSettings(array $settings)
    {
        return new class($settings) {
            public $settings;
            public function __construct(array $settings) { $this->settings = $settings; }
        };
    }

    public function test_build_allowed_payment_methods_includes_wallets_when_enabled()
    {
        $gateway = $this->gatewayWithSettings(['wallets_enabled' => 'yes']);
        $methods = WC_Conekta_REST_API::build_allowed_payment_methods($gateway);
        $this->assertEquals(['card', 'apple', 'google'], $methods);
    }

    public function test_build_allowed_payment_methods_excludes_wallets_when_disabled()
    {
        $gateway = $this->gatewayWithSettings(['wallets_enabled' => 'no']);
        $methods = WC_Conekta_REST_API::build_allowed_payment_methods($gateway);
        $this->assertEquals(['card'], $methods);
    }

    public function test_build_allowed_payment_methods_defaults_to_enabled_for_legacy_settings()
    {
        // Merchants who upgrade without re-saving settings have no
        // wallets_enabled key — must keep wallets ON by default so existing
        // checkouts don't lose Apple/Google Pay silently.
        $gateway = $this->gatewayWithSettings([]);
        $methods = WC_Conekta_REST_API::build_allowed_payment_methods($gateway);
        $this->assertContains('apple', $methods);
        $this->assertContains('google', $methods);
        $this->assertContains('card', $methods);
    }

    public function test_build_allowed_payment_methods_uses_sdk_constant_for_card()
    {
        $gateway = $this->gatewayWithSettings(['wallets_enabled' => 'no']);
        $methods = WC_Conekta_REST_API::build_allowed_payment_methods($gateway);
        $this->assertEquals(\Conekta\Model\OrderCheckoutRequest::ALLOWED_PAYMENT_METHODS_CARD, $methods[0]);
    }

    // -------------------------------------------------------
    // resolve_address_source — block-level shipping/billing choice
    // for the Conekta shipping_contact. Shipping wins only when the
    // customer actually filled it (keyed on shipping_address_1).
    // -------------------------------------------------------

    /**
     * Build a customer-like stub exposing get_{shipping,billing}_* getters.
     */
    private function makeAddressCustomer(array $shipping, array $billing)
    {
        // Real getter methods (not __call): resolve_address_source guards with
        // method_exists(), which does NOT see __call-handled methods — and the
        // real WC_Customer exposes these as concrete methods anyway.
        return new class($shipping, $billing) {
            private $shipping;
            private $billing;
            public function __construct($shipping, $billing) {
                $this->shipping = $shipping;
                $this->billing  = $billing;
            }
            private function s($k) { return $this->shipping[$k] ?? ''; }
            private function b($k) { return $this->billing[$k] ?? ''; }
            public function get_shipping_first_name() { return $this->s('first_name'); }
            public function get_shipping_last_name()  { return $this->s('last_name'); }
            public function get_shipping_address_1()  { return $this->s('address_1'); }
            public function get_shipping_city()       { return $this->s('city'); }
            public function get_shipping_state()      { return $this->s('state'); }
            public function get_shipping_country()    { return $this->s('country'); }
            public function get_shipping_postcode()   { return $this->s('postcode'); }
            public function get_shipping_phone()      { return $this->s('phone'); }
            public function get_billing_first_name()  { return $this->b('first_name'); }
            public function get_billing_last_name()   { return $this->b('last_name'); }
            public function get_billing_address_1()   { return $this->b('address_1'); }
            public function get_billing_city()        { return $this->b('city'); }
            public function get_billing_state()       { return $this->b('state'); }
            public function get_billing_country()     { return $this->b('country'); }
            public function get_billing_postcode()    { return $this->b('postcode'); }
            public function get_billing_phone()       { return $this->b('phone'); }
        };
    }

    /**
     * The reported bug: address typed in billing, shipping carries only the
     * theme-prefilled state/country. Must use the billing block as a whole,
     * NOT mix the billing street with the shipping state.
     */
    public function test_resolve_address_source_uses_billing_when_shipping_empty()
    {
        $customer = $this->makeAddressCustomer(
            // shipping: only state/country pre-filled, no street, no phone
            ['state' => 'DF', 'country' => 'MX'],
            [
                'first_name' => 'fran', 'last_name' => 'carero',
                'address_1' => 'av siempre viva', 'city' => 'cdmx',
                'state' => 'DF', 'country' => 'MX', 'postcode' => '11011',
                'phone' => '3143159054',
            ]
        );

        $addr = WC_Conekta_REST_API::resolve_address_source($customer);

        $this->assertEquals('av siempre viva', $addr['address_1']);
        $this->assertEquals('cdmx', $addr['city']);
        $this->assertEquals('11011', $addr['postcode']);
        $this->assertEquals('fran', $addr['first_name']);
        $this->assertEquals('carero', $addr['last_name']);
        // phone follows the billing block (the one with data)
        $this->assertEquals('3143159054', $addr['phone']);
    }

    /**
     * Regression for the 422 "Invalid format for shipping_contact ... city":
     * the chosen block (shipping here — it has the street) is missing the city,
     * so without a fallback we'd send an EMPTY city and Conekta rejects the
     * whole order. The city must borrow the other block's value instead of
     * going out blank.
     */
    public function test_resolve_address_source_city_falls_back_when_chosen_block_empty()
    {
        $customer = $this->makeAddressCustomer(
            // shipping wins (has the street) but the city slot is empty
            [
                'first_name' => 'Ana', 'last_name' => 'Lopez',
                'address_1' => 'Av Reforma 100', 'city' => '',
                'state' => 'DF', 'country' => 'MX', 'postcode' => '06600',
                'phone' => '5512345678',
            ],
            // billing carries the real city
            ['city' => 'Ciudad de Mexico']
        );

        $addr = WC_Conekta_REST_API::resolve_address_source($customer);

        $this->assertEquals('Av Reforma 100', $addr['address_1']);
        $this->assertNotSame('', $addr['city'], 'city must never be sent empty');
        $this->assertEquals('Ciudad de Mexico', $addr['city']);
    }

    /**
     * Regression for the "customer object shows Cliente / 0000000000" bug:
     * the shopper filled ONLY the shipping block (billing empty) — the common
     * WC Blocks case. resolve_address_source feeds BOTH customer_info and
     * shipping_contact, so it must return the real shipping name + phone here;
     * otherwise customer_info falls back to the 'Cliente' / 0000000000 defaults.
     */
    public function test_resolve_address_source_customer_name_from_shipping_when_billing_empty()
    {
        $customer = $this->makeAddressCustomer(
            [
                'first_name' => 'blocks', 'last_name' => 'User',
                'address_1' => 'Calle Test lisa', 'city' => 'CDMX',
                'state' => 'DF', 'country' => 'MX', 'postcode' => '11010',
                'phone' => '3143159054',
            ],
            [] // billing completely empty — the exact bug scenario
        );

        $addr = WC_Conekta_REST_API::resolve_address_source($customer);
        $name = trim($addr['first_name'] . ' ' . $addr['last_name']);

        // These are exactly what build_snapshot puts into customer_info.name /
        // customer_info.phone — non-empty, so it won't fall back to defaults.
        $this->assertEquals('blocks User', $name, 'customer name must come from shipping, not default to Cliente');
        $this->assertEquals('3143159054', $addr['phone'], 'customer phone must come from shipping, not default to 0000000000');
        $this->assertNotSame('', $name);
        $this->assertNotSame('', $addr['phone']);
    }

    /**
     * When shipping is actually filled, use the shipping block as a whole.
     */
    public function test_resolve_address_source_uses_shipping_when_present()
    {
        $customer = $this->makeAddressCustomer(
            [
                'first_name' => 'envio', 'last_name' => 'destino',
                'address_1' => 'calle envio 99', 'city' => 'Monterrey',
                'state' => 'NL', 'country' => 'MX', 'postcode' => '64000',
                'phone' => '8111111111',
            ],
            [
                'first_name' => 'fact', 'last_name' => 'uracion',
                'address_1' => 'calle billing 1', 'city' => 'CDMX',
                'state' => 'DF', 'country' => 'MX', 'postcode' => '11011',
                'phone' => '5522222222',
            ]
        );

        $addr = WC_Conekta_REST_API::resolve_address_source($customer);

        $this->assertEquals('calle envio 99', $addr['address_1']);
        $this->assertEquals('Monterrey', $addr['city']);
        $this->assertEquals('NL', $addr['state']);
        $this->assertEquals('64000', $addr['postcode']);
        $this->assertEquals('envio', $addr['first_name']);
        // phone follows the shipping block (the one in use)
        $this->assertEquals('8111111111', $addr['phone']);
    }

    /**
     * Shipping address present but its name empty: address comes from shipping,
     * receiver name falls back to billing so it is never blank.
     */
    public function test_resolve_address_source_name_falls_back_to_billing()
    {
        $customer = $this->makeAddressCustomer(
            [
                'address_1' => 'calle envio 99', 'city' => 'Monterrey',
                'state' => 'NL', 'country' => 'MX', 'postcode' => '64000',
            ],
            ['first_name' => 'fran', 'last_name' => 'carero']
        );

        $addr = WC_Conekta_REST_API::resolve_address_source($customer);

        $this->assertEquals('calle envio 99', $addr['address_1']);
        $this->assertEquals('fran', $addr['first_name']);
        $this->assertEquals('carero', $addr['last_name']);
    }

    /**
     * Whitespace-only shipping street counts as empty -> falls back to billing.
     */
    public function test_resolve_address_source_treats_whitespace_shipping_as_empty()
    {
        $customer = $this->makeAddressCustomer(
            ['address_1' => '   ', 'state' => 'DF', 'country' => 'MX'],
            [
                'first_name' => 'fran', 'address_1' => 'av billing 5',
                'city' => 'cdmx', 'state' => 'DF', 'country' => 'MX',
                'postcode' => '11011',
            ]
        );

        $addr = WC_Conekta_REST_API::resolve_address_source($customer);

        $this->assertEquals('av billing 5', $addr['address_1']);
        $this->assertEquals('11011', $addr['postcode']);
    }

    /**
     * Shipping block is in use but has no phone: the contact phone falls back
     * to the billing phone so the shipping_contact phone is never empty.
     */
    public function test_resolve_address_source_phone_falls_back_to_other_block()
    {
        $customer = $this->makeAddressCustomer(
            [
                'first_name' => 'envio', 'address_1' => 'calle envio 99',
                'city' => 'Monterrey', 'state' => 'NL', 'country' => 'MX',
                'postcode' => '64000',
                // no shipping phone
            ],
            ['phone' => '5522222222']
        );

        $addr = WC_Conekta_REST_API::resolve_address_source($customer);

        $this->assertEquals('calle envio 99', $addr['address_1']);
        $this->assertEquals('5522222222', $addr['phone']);
    }

    // -------------------------------------------------------
    // shipping_contact_hash — detects address changes across
    // checkout-request POSTs so the placeholder "Pendiente" gets
    // replaced once the customer types the real address.
    // -------------------------------------------------------

    public function test_shipping_contact_hash_empty_returns_empty_string()
    {
        // First POST before the customer types the address: the snapshot
        // returns shipping_contact=[] and the stored hash must be the empty
        // string so a later real address compares as "changed".
        $this->assertSame('', WC_Conekta_REST_API::shipping_contact_hash([]));
    }

    public function test_shipping_contact_hash_is_stable_for_same_input()
    {
        $contact = [
            'phone'    => '5555555555',
            'receiver' => 'Test User',
            'address'  => [
                'street1'     => 'Av Test 123',
                'city'        => 'CDMX',
                'state'       => 'DF',
                'country'     => 'MX',
                'postal_code' => '11010',
            ],
        ];

        $this->assertSame(
            WC_Conekta_REST_API::shipping_contact_hash($contact),
            WC_Conekta_REST_API::shipping_contact_hash($contact)
        );
    }

    public function test_shipping_contact_hash_changes_when_address_changes()
    {
        $a = [
            'phone'    => '5555555555',
            'receiver' => 'Test User',
            'address'  => ['street1' => 'Av Test 123', 'postal_code' => '11010', 'country' => 'MX'],
        ];
        $b = $a;
        $b['address']['street1'] = 'Calle Otra 456';

        $this->assertNotSame(
            WC_Conekta_REST_API::shipping_contact_hash($a),
            WC_Conekta_REST_API::shipping_contact_hash($b)
        );
    }

    public function test_shipping_contact_hash_placeholder_differs_from_real_address()
    {
        // The 'Pendiente' placeholder is the seeded value the create path
        // injects when the snapshot is still empty. Once the customer types
        // a real address, the hash MUST differ so the unchanged short-circuit
        // does not skip the update that would overwrite the placeholder.
        $placeholder = [
            'phone'    => '0000000000',
            'receiver' => 'Cliente',
            'address'  => [
                'street1'     => 'Pendiente',
                'postal_code' => '00000',
                'city'        => 'Pendiente',
                'state'       => 'Pendiente',
                'country'     => 'MX',
            ],
        ];
        $real = [
            'phone'    => '5555555555',
            'receiver' => 'Test User',
            'address'  => [
                'street1'     => 'Av Test 123',
                'postal_code' => '11010',
                'city'        => 'CDMX',
                'state'       => 'DF',
                'country'     => 'MX',
            ],
        ];

        $this->assertNotSame(
            WC_Conekta_REST_API::shipping_contact_hash($placeholder),
            WC_Conekta_REST_API::shipping_contact_hash($real)
        );
    }

    public function test_shipping_contact_hash_is_sensitive_to_key_order_in_address()
    {
        // md5(json_encode(...)) hashes the serialized form, which preserves
        // PHP array order. This is acceptable because build_snapshot always
        // emits the same key order — the test pins that contract so a future
        // refactor that reorders keys doesn't silently break the cache hit.
        $a = ['address' => ['street1' => 'Av 1', 'postal_code' => '11010']];
        $b = ['address' => ['postal_code' => '11010', 'street1' => 'Av 1']];

        $this->assertNotSame(
            WC_Conekta_REST_API::shipping_contact_hash($a),
            WC_Conekta_REST_API::shipping_contact_hash($b)
        );
    }


    // -------------------------------------------------------
    // OrderUpdate customer_info regression — pin the SDK
    // contract that lets the update path push a fresh
    // customer_info.phone to Conekta. Without this support
    // a stale phone left over from the create call would
    // never be replaced and the merchant dashboard / Conekta
    // antifraud would see the wrong number.
    // -------------------------------------------------------

    public function test_order_update_accepts_customer_info_via_sdk()
    {
        // Locks the conekta-php >= 7.1.0 contract: OrderUpdate must accept
        // customer_info with phone. If the SDK is rolled back to a version
        // that doesn't expose this setter (early 7.0.x lacked it on the
        // PUT model) the test fails BEFORE the silent regression — phone
        // stuck at the create-time value — ships to production.
        $update = new \Conekta\Model\OrderUpdate();
        $update->setCustomerInfo(new \Conekta\Model\OrderUpdateCustomerInfo([
            'name'  => 'Test User',
            'phone' => '3143159054',
        ]));
        $info = $update->getCustomerInfo();
        $this->assertNotNull($info, 'OrderUpdate must hold the customer_info we set');
        $this->assertSame('3143159054', $info->getPhone());
        $this->assertSame('Test User',  $info->getName());
    }

    public function test_order_update_accepts_shipping_contact_via_sdk()
    {
        // Same contract pin for the shipping_contact path — without it the
        // 'Pendiente' placeholder never gets replaced on PUT.
        $update = new \Conekta\Model\OrderUpdate();
        $update->setShippingContact(new \Conekta\Model\CustomerShippingContactsRequest([
            'phone'    => '3143159054',
            'receiver' => 'Test User',
            'address'  => [
                'street1'     => 'Calle Test 123',
                'postal_code' => '11010',
                'country'     => 'MX',
            ],
        ]));
        $contact = $update->getShippingContact();
        $this->assertNotNull($contact);
        $this->assertSame('3143159054', $contact->getPhone());
    }

    // -------------------------------------------------------
    // customer_became_real — gates the placeholder->real recreate
    // of the Conekta order (created early with 'Cliente').
    // -------------------------------------------------------

    public function test_customer_became_real_from_empty_to_real()
    {
        // Order created before the name was typed (empty) -> now real: recreate.
        $this->assertTrue(WC_Conekta_REST_API::customer_became_real('', 'Carolina Rivera'));
    }

    public function test_customer_became_real_from_placeholder_to_real()
    {
        // Created with the 'Cliente' placeholder -> real name: recreate.
        $this->assertTrue(WC_Conekta_REST_API::customer_became_real('Cliente', 'Carolina Rivera'));
    }

    public function test_customer_became_real_false_when_already_real()
    {
        // Already had a real name -> don't recreate (avoids churn / extra orders).
        $this->assertFalse(WC_Conekta_REST_API::customer_became_real('Carolina Rivera', 'Carolina Rivera'));
    }

    public function test_customer_became_real_false_when_still_placeholder()
    {
        $this->assertFalse(WC_Conekta_REST_API::customer_became_real('', ''));
        $this->assertFalse(WC_Conekta_REST_API::customer_became_real('Cliente', 'Cliente'));
        $this->assertFalse(WC_Conekta_REST_API::customer_became_real('Cliente', ''));
    }

    public function test_customer_became_real_uses_the_default_name_constant()
    {
        // The placeholder is the centralized DEFAULT_CUSTOMER_NAME, not a literal.
        $this->assertFalse(WC_Conekta_REST_API::customer_became_real(
            WC_Conekta_REST_API::DEFAULT_CUSTOMER_NAME,
            WC_Conekta_REST_API::DEFAULT_CUSTOMER_NAME
        ));
        $this->assertTrue(WC_Conekta_REST_API::customer_became_real(
            WC_Conekta_REST_API::DEFAULT_CUSTOMER_NAME,
            'Diego Flores'
        ));
    }

    // -------------------------------------------------------
    // apply_address_from_body — closes the race where WC Blocks
    // debounces its own `update-customer` REST call AFTER our
    // /checkout-request POST has already hit the server. Without
    // this helper, build_snapshot would read a stale
    // WC()->customer and the cache-key would match the previous
    // hash, returning mode=unchanged and leaving the Conekta
    // order with the old shipping address.
    // -------------------------------------------------------

    private function freshCustomer()
    {
        // Lightweight stand-in. Setters are declared explicitly because
        // apply_address_from_body() uses method_exists() to gate writes,
        // and method_exists() ignores PHP's __call magic.
        return new class {
            public string $billing_first_name = '';
            public string $billing_last_name = '';
            public string $billing_address_1 = '';
            public string $billing_city = '';
            public string $billing_state = '';
            public string $billing_postcode = '';
            public string $billing_country = '';
            public string $billing_phone = '';
            public string $shipping_first_name = '';
            public string $shipping_last_name = '';
            public string $shipping_address_1 = '';
            public string $shipping_city = '';
            public string $shipping_state = '';
            public string $shipping_postcode = '';
            public string $shipping_country = '';
            public string $shipping_phone = '';
            public function set_billing_first_name($v)  { $this->billing_first_name  = $v; }
            public function set_billing_last_name($v)   { $this->billing_last_name   = $v; }
            public function set_billing_address_1($v)   { $this->billing_address_1   = $v; }
            public function set_billing_city($v)        { $this->billing_city        = $v; }
            public function set_billing_state($v)       { $this->billing_state       = $v; }
            public function set_billing_postcode($v)    { $this->billing_postcode    = $v; }
            public function set_billing_country($v)     { $this->billing_country     = $v; }
            public function set_billing_phone($v)       { $this->billing_phone       = $v; }
            public function set_shipping_first_name($v) { $this->shipping_first_name = $v; }
            public function set_shipping_last_name($v)  { $this->shipping_last_name  = $v; }
            public function set_shipping_address_1($v)  { $this->shipping_address_1  = $v; }
            public function set_shipping_city($v)       { $this->shipping_city       = $v; }
            public function set_shipping_state($v)      { $this->shipping_state      = $v; }
            public function set_shipping_postcode($v)   { $this->shipping_postcode   = $v; }
            public function set_shipping_country($v)    { $this->shipping_country    = $v; }
            public function set_shipping_phone($v)      { $this->shipping_phone      = $v; }
        };
    }

    public function test_apply_address_from_body_writes_only_non_empty_fields()
    {
        $customer = $this->freshCustomer();
        $written = WC_Conekta_REST_API::apply_address_from_body($customer, 'shipping', [
            'first_name' => 'Test',
            'address_1'  => 'Calle Test chavito',
            'city'       => '',   // empty — should be skipped
            'phone'      => '3143159054',
        ]);

        $this->assertSame(['first_name', 'address_1', 'phone'], $written);
        $this->assertSame('Test',                $customer->shipping_first_name);
        $this->assertSame('Calle Test chavito',  $customer->shipping_address_1);
        $this->assertSame('3143159054',          $customer->shipping_phone);
    }

    public function test_apply_address_from_body_overrides_stale_value_in_customer()
    {
        // Exact scenario from the merchant: WC()->customer had the old
        // address "lisa" because Blocks hadn't synced yet, the user typed
        // "chavito", and our POST landed first. The body override must win.
        $customer = $this->freshCustomer();
        $customer->shipping_address_1 = 'Calle Test lisa'; // stale
        WC_Conekta_REST_API::apply_address_from_body($customer, 'shipping', [
            'address_1' => 'Calle Test chavito',
        ]);
        $this->assertSame('Calle Test chavito', $customer->shipping_address_1);
    }

    public function test_apply_address_from_body_writes_separate_billing_and_shipping_setters()
    {
        // The helper must use set_billing_<field> vs set_shipping_<field>
        // — sending billing values into shipping slots would silently
        // duplicate the address and break checkouts where the user has
        // distinct billing and shipping.
        $customer = $this->freshCustomer();
        WC_Conekta_REST_API::apply_address_from_body($customer, 'billing',  ['address_1' => 'Calle Bill 1']);
        WC_Conekta_REST_API::apply_address_from_body($customer, 'shipping', ['address_1' => 'Calle Ship 1']);
        $this->assertSame('Calle Bill 1', $customer->billing_address_1);
        $this->assertSame('Calle Ship 1', $customer->shipping_address_1);
    }

    public function test_apply_address_from_body_no_op_for_empty_or_invalid_input()
    {
        $customer = $this->freshCustomer();
        $customer->shipping_address_1 = 'Calle Test lisa'; // existing value must survive

        $this->assertSame([], WC_Conekta_REST_API::apply_address_from_body($customer, 'shipping', []));
        $this->assertSame([], WC_Conekta_REST_API::apply_address_from_body($customer, 'shipping', null));
        $this->assertSame([], WC_Conekta_REST_API::apply_address_from_body($customer, 'invalid_type', ['address_1' => 'X']));
        $this->assertSame([], WC_Conekta_REST_API::apply_address_from_body(null,      'shipping', ['address_1' => 'X']));

        $this->assertSame('Calle Test lisa', $customer->shipping_address_1);
    }

    public function test_apply_address_from_body_ignores_fields_outside_allowlist()
    {
        // Defense-in-depth: a malicious client can't write arbitrary
        // setters via this endpoint (e.g. set_billing_email). Only the
        // known address fields go through — the returned list reflects
        // exactly what was applied, so non-allowlisted keys are absent.
        $customer = $this->freshCustomer();
        $written = WC_Conekta_REST_API::apply_address_from_body($customer, 'billing', [
            'first_name' => 'A',
            'email'      => 'evil@example.com',
            'admin'      => true,
            'role'       => 'administrator',
        ]);
        $this->assertSame(['first_name'], $written);
        $this->assertSame('A', $customer->billing_first_name);
    }

    // -------------------------------------------------------
    // tag_card_charges_with_wc_order (reverse trace via updateCharge)
    // No Mockoon: the ChargesApi is injected as a mock.
    // -------------------------------------------------------

    /**
     * Build a fake OrderResponse-like object exposing getCharges()->getData(),
     * where each charge has getId() and getPaymentMethod()->getObject().
     *
     * @param array<array{id:string,object:string}> $charges
     */
    private function fakeConektaOrderWithCharges(array $charges)
    {
        $charge_objects = array_map(function (array $c) {
            return new class($c['id'], $c['object']) {
                private $id;
                private $object;
                public function __construct($id, $object) { $this->id = $id; $this->object = $object; }
                public function getId() { return $this->id; }
                public function getPaymentMethod() {
                    return new class($this->object) {
                        private $object;
                        public function __construct($object) { $this->object = $object; }
                        public function getObject() { return $this->object; }
                    };
                }
            };
        }, $charges);

        return new class($charge_objects) {
            private $charges;
            public function __construct($charges) { $this->charges = $charges; }
            public function getCharges() {
                return new class($this->charges) {
                    private $data;
                    public function __construct($data) { $this->data = $data; }
                    public function getData() { return $this->data; }
                };
            }
        };
    }

    /**
     * Build a taggable gateway whose get_charges_api_instance() returns the
     * given ChargesApi mock, with settings/version populated.
     */
    private function createTaggableGateway($chargesApiMock): WC_Conekta_Gateway
    {
        TaggableConektaGateway::$stubChargesApi = $chargesApiMock;
        $gateway = $this->createPartialMock(TaggableConektaGateway::class, []);

        $ref  = new ReflectionClass($gateway);
        $prop = $ref->getProperty('settings');
        $prop->setAccessible(true);
        $prop->setValue($gateway, ['cards_api_key' => 'key_test_123']);

        return $gateway;
    }

    public function test_tag_card_charges_stamps_wc_order_id_on_card_payment_charge()
    {
        $captured = null;
        $api = $this->createMock(\Conekta\Api\ChargesApi::class);
        $api->expects($this->once())
            ->method('updateCharge')
            ->with(
                $this->equalTo('charge_card_1'),
                $this->callback(function ($req) use (&$captured) {
                    $captured = $req;
                    return $req instanceof \Conekta\Model\ChargeUpdateRequest;
                })
            );

        $gateway = $this->createTaggableGateway($api);
        $order   = new WC_Order(1309);
        $conekta_order = $this->fakeConektaOrderWithCharges([
            ['id' => 'charge_card_1', 'object' => 'card_payment'],
        ]);

        $this->invokeMethod($gateway, 'tag_card_charges_with_wc_order', [$order, $conekta_order]);

        $this->assertSame('1309', $captured->getReferenceId());
    }

    public function test_tag_card_charges_skips_non_card_payment_charges()
    {
        $api = $this->createMock(\Conekta\Api\ChargesApi::class);
        // Only the card_payment charge is tagged; cash/oxxo charges are skipped.
        $api->expects($this->once())
            ->method('updateCharge')
            ->with($this->equalTo('charge_card_1'), $this->anything());

        $gateway = $this->createTaggableGateway($api);
        $order   = new WC_Order(1310);
        $conekta_order = $this->fakeConektaOrderWithCharges([
            ['id' => 'charge_cash_1', 'object' => 'cash_payment'],
            ['id' => 'charge_card_1', 'object' => 'card_payment'],
        ]);

        $this->invokeMethod($gateway, 'tag_card_charges_with_wc_order', [$order, $conekta_order]);
    }

    public function test_tag_card_charges_tags_every_card_payment_charge()
    {
        $api = $this->createMock(\Conekta\Api\ChargesApi::class);
        $api->expects($this->exactly(2))->method('updateCharge');

        $gateway = $this->createTaggableGateway($api);
        $order   = new WC_Order(1311);
        $conekta_order = $this->fakeConektaOrderWithCharges([
            ['id' => 'charge_card_1', 'object' => 'card_payment'],
            ['id' => 'charge_card_2', 'object' => 'card_payment'],
        ]);

        $this->invokeMethod($gateway, 'tag_card_charges_with_wc_order', [$order, $conekta_order]);
    }

    public function test_tag_card_charges_swallows_updatecharge_exception()
    {
        $api = $this->createMock(\Conekta\Api\ChargesApi::class);
        $api->method('updateCharge')->willThrowException(new \Exception('boom'));

        $gateway = $this->createTaggableGateway($api);
        $order   = new WC_Order(1312);
        $conekta_order = $this->fakeConektaOrderWithCharges([
            ['id' => 'charge_card_1', 'object' => 'card_payment'],
        ]);

        // Best-effort: a failing updateCharge must NOT propagate.
        $this->invokeMethod($gateway, 'tag_card_charges_with_wc_order', [$order, $conekta_order]);
        $this->assertTrue(true);
    }

    public function test_tag_card_charges_noop_when_no_charges()
    {
        $api = $this->createMock(\Conekta\Api\ChargesApi::class);
        $api->expects($this->never())->method('updateCharge');

        $gateway = $this->createTaggableGateway($api);
        $order   = new WC_Order(1313);
        $conekta_order = $this->fakeConektaOrderWithCharges([]);

        $this->invokeMethod($gateway, 'tag_card_charges_with_wc_order', [$order, $conekta_order]);
    }

    /**
     * Integration: drive the method against the REAL ChargesApi pointed at the
     * Conekta mock server (no injected mock). Proves the full wiring end-to-end:
     * get_charges_api_instance builds a usable client, the ChargeUpdateRequest
     * serializes, the PUT /charges/{id} is sent and the 200 response is parsed
     * without error. Charge id 6524722f28c7ba0016a5b17d is the one the official
     * mock answers 200 for.
     *
     * @group mockoon
     * @doesNotPerformAssertions
     */
    public function test_tag_card_charges_tags_via_mock_server()
    {
        $this->requireMockoon();

        $gateway = $this->createConfiguredGateway();
        $order   = new WC_Order(1314);
        $conekta_order = $this->fakeConektaOrderWithCharges([
            ['id' => '6524722f28c7ba0016a5b17d', 'object' => 'card_payment'],
        ]);

        // Must complete without throwing against the real mock 200 response.
        $this->invokeMethod($gateway, 'tag_card_charges_with_wc_order', [$order, $conekta_order]);
    }

    /**
     * Integration: a charge id the mock answers 500 for must be swallowed —
     * a charge-tagging failure never breaks the completion flow.
     *
     * @group mockoon
     * @doesNotPerformAssertions
     */
    public function test_tag_card_charges_swallows_real_api_error_against_mock_server()
    {
        $this->requireMockoon();

        $gateway = $this->createConfiguredGateway();
        $order   = new WC_Order(1315);
        $conekta_order = $this->fakeConektaOrderWithCharges([
            ['id' => '6a3027a19ef944001b17a789', 'object' => 'card_payment'],
        ]);

        // Mock returns 500 for this charge id; method must swallow it, not throw.
        $this->invokeMethod($gateway, 'tag_card_charges_with_wc_order', [$order, $conekta_order]);
    }

    // -------------------------------------------------------
    // mark_order_paid — draft promotion + idempotency
    //
    // WooCommerce's payment_complete() silently ignores orders in
    // 'checkout-draft' (not a valid status for payment completion), leaving
    // paid Blocks orders invisible in the admin. mark_order_paid must promote
    // the draft to pending first, then complete.
    // -------------------------------------------------------

    public function test_mark_order_paid_promotes_checkout_draft_and_completes()
    {
        $order = new WC_Order(2001);
        $order->set_status('checkout-draft');

        WC_Conekta_Plugin::mark_order_paid($order, 'ord_draft_1', 'nota de prueba');

        $this->assertEquals('completed', $order->get_status());
        $this->assertEquals('conekta', $order->get_payment_method());
        $this->assertEquals('ord_draft_1', $order->get_meta('_transaction_id'));
    }

    public function test_mark_order_paid_completes_pending_order()
    {
        $order = new WC_Order(2002);
        $order->set_status('pending');
        $order->set_payment_method('conekta');

        WC_Conekta_Plugin::mark_order_paid($order, 'ord_pend_1', 'nota');

        $this->assertEquals('completed', $order->get_status());
        $this->assertEquals('conekta', $order->get_payment_method());
    }

    public function test_mark_order_paid_is_idempotent_on_already_paid_order()
    {
        $order = new WC_Order(2003);
        $order->set_status('processing');

        WC_Conekta_Plugin::mark_order_paid($order, 'ord_again_1', 'nota');

        // No re-completion: the stub would flip to 'completed' if
        // payment_complete had run again.
        $this->assertEquals('processing', $order->get_status());
        $this->assertSame('', (string) $order->get_meta('_transaction_id'));
    }

    public function test_mark_order_paid_does_not_override_existing_payment_method_on_draft()
    {
        $order = new WC_Order(2004);
        $order->set_status('checkout-draft');
        $order->set_payment_method('conekta_cash');

        WC_Conekta_Plugin::mark_order_paid($order, 'ord_draft_2', 'nota');

        $this->assertEquals('completed', $order->get_status());
        $this->assertEquals('conekta_cash', $order->get_payment_method());
    }

    // -------------------------------------------------------
    // Order-first classic flow: payload builders fed to the pre-charge PUT.
    // These are what kill the 'Cliente'/'Pendiente' placeholder complaints —
    // every paid Conekta order must carry the real WC order data.
    // -------------------------------------------------------

    public function test_customer_info_from_order_uses_real_billing_data()
    {
        $gateway = $this->createConfiguredGateway();
        $order   = new WC_Order(2101);

        $info = $gateway->customer_info_from_order($order);

        $this->assertEquals('John Doe', $info['name']);
        $this->assertEquals('john@example.com', $info['email']);
        $this->assertEquals('+5215555555555', $info['phone']);
    }

    public function test_shipping_contact_from_order_builds_real_address()
    {
        $gateway = $this->createConfiguredGateway();
        $order   = new WC_Order(2102);

        $contact = $gateway->shipping_contact_from_order($order);

        $this->assertEquals('John Doe', $contact['receiver']);
        $this->assertEquals('+5215555555555', $contact['phone']);
        $this->assertEquals('Calle Test 123', $contact['address']['street1']);
        // street2 must ALWAYS be present as a string — Conekta accepts ''
        // but rejects null, and omitting it would leave a stale colonia on
        // the update path.
        $this->assertArrayHasKey('street2', $contact['address']);
        $this->assertSame('', $contact['address']['street2']);
        $this->assertEquals('CDMX', $contact['address']['city']);
        $this->assertEquals('06600', $contact['address']['postal_code']);
        $this->assertEquals('MX', $contact['address']['country']);
    }

    /**
     * Order-first: with no server-side checkout state (no Conekta order was
     * ever created for this session) process_payment must fail WITHOUT
     * charging — and without the legacy conekta_order_id POST it must not
     * try to complete anything.
     */
    public function test_process_payment_order_first_fails_without_checkout_state()
    {
        $gateway = $this->createConfiguredGateway();
        $_POST   = [];

        $result = $gateway->process_payment(2103);

        $this->assertEquals('failure', $result['result']);
        $this->assertArrayNotHasKey('conekta_pending_payment', $result);
    }

    // -------------------------------------------------------
    // Helpers
    // -------------------------------------------------------

    private function invokeMethod($object, string $method, array $args = [])
    {
        $ref = new ReflectionMethod($object, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($object, $args);
    }
}

/**
 * Test seam: overrides get_charges_api_instance() so tag_card_charges_with_wc_order
 * uses an injected ChargesApi mock instead of building a real Guzzle-backed client.
 */
class TaggableConektaGateway extends WC_Conekta_Gateway
{
    public static $stubChargesApi;

    public static function get_charges_api_instance(string $api_key, string $version): \Conekta\Api\ChargesApi
    {
        return self::$stubChargesApi;
    }
}

/**
 * Test seam: overrides get_api_instance() so the completion flow
 * (complete_wc_order_from_conekta) can be driven end to end with an injected
 * OrdersApi mock — no HTTP, no mock server. get_api_instance is static, so a
 * subclass override is the only way to intercept it (PHPUnit cannot stub
 * static methods).
 */
class Conekta_Gateway_With_Fake_Api extends WC_Conekta_Gateway
{
    public static $fake_api;

    public static function get_api_instance(string $api_key, string $version): \Conekta\Api\OrdersApi
    {
        return self::$fake_api;
    }
}
