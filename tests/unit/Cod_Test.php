<?php
/**
 * The service.cod block is sent only on a COD order or when the merchant typed
 * an amount; with no "cod" key at all otherwise.
 */

require_once dirname(__DIR__) . '/QuoteFlowTestCase.php';

class Cod_Test extends Livraria_Quote_Flow_TestCase {

    public function setUp(): void {
        parent::setUp();
        $this->routes['/users/me/sender-profile'] = $this->json(200, array(
            'id' => 'sp-invented-1',
            'name' => 'Magazin Exemplu SRL',
            'email' => 'expeditor@example.com',
            'phoneCountryCode' => '+40',
            'phoneNSN' => '700000001',
            'country' => 'Romania',
            'county' => 'Bucuresti',
            'city' => 'Bucuresti',
            'postcode' => '010101',
            'street' => 'Strada Exemplu 1',
            'codIban' => 'RO00XXXX0000000000000000',
        ));
    }

    private function service_for($order, array $custom = array()) {
        $result = $this->handler()->get_quotes_for_order($order->get_id(), $custom);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        return $this->sent('/public/awb/quotes')['service'];
    }

    public function test_a_prepaid_order_sends_no_cod_key() {
        $service = $this->service_for($this->order(801, array('payment_method' => 'bacs', 'payment_method_title' => 'Direct bank transfer')));
        $this->assertArrayNotHasKey('cod', $service);
        $this->assertArrayHasKey('insurance', $service);
    }

    public function test_the_cod_gateway_collects_the_order_total_into_the_profile_iban() {
        $service = $this->service_for($this->order(802, array('payment_method' => 'cod', 'payment_method_title' => 'Cash on delivery', 'total' => '149.90')));
        $this->assertSame(array('amount' => 149.9, 'collector' => 'CLIENT', 'bankAccount' => 'RO00XXXX0000000000000000'), $service['cod']);
    }

    public function test_cod_titles_are_recognised() {
        foreach (array('Plata ramburs la livrare', 'Numerar la livrare', 'Pay on delivery', 'Payment on Delivery') as $title) {
            $order = new Livraria_Fake_Order(803, array('payment_method' => 'custom_gateway', 'payment_method_title' => $title));
            $this->assertTrue(Livraria_Order_Handler::is_cod_order($order), $title);
        }
        foreach (array('Card online', 'Barcode wallet', 'Direct bank transfer', '') as $title) {
            $order = new Livraria_Fake_Order(804, array('payment_method' => 'custom_gateway', 'payment_method_title' => $title));
            $this->assertFalse(Livraria_Order_Handler::is_cod_order($order), $title);
        }
    }

    public function test_a_typed_amount_on_a_prepaid_order_sends_cod() {
        $service = $this->service_for($this->order(805), array('cod_amount' => 50));
        $this->assertSame(50.0, (float) $service['cod']['amount']);
        $this->assertSame('CLIENT', $service['cod']['collector']);
    }

    public function test_a_typed_amount_replaces_the_order_total() {
        $service = $this->service_for($this->order(806, array('payment_method' => 'cod', 'total' => '149.90')), array('cod_amount' => 99.5));
        $this->assertSame(99.5, (float) $service['cod']['amount']);
    }

    public function test_a_zero_typed_amount_sends_no_cod_key() {
        $this->assertArrayNotHasKey('cod', $this->service_for($this->order(807), array('cod_amount' => 0)));
        $this->assertArrayNotHasKey('cod', $this->service_for($this->order(808, array('payment_method' => 'cod')), array('cod_amount' => 0)));
    }

    private function profile($id, $name, $iban = null) {
        $profile = array(
            'id' => $id, 'name' => $name, 'email' => 'expeditor@example.com',
            'phoneCountryCode' => '+40', 'phoneNSN' => '700000002',
            'country' => 'Romania', 'county' => 'Bucuresti', 'city' => 'Bucuresti', 'postcode' => '010101', 'street' => 'Strada Exemplu 2',
        );
        if ($iban !== null) {
            $profile['codIban'] = $iban;
        }
        return $profile;
    }

    public function test_cod_on_a_profile_without_an_iban_stops_before_the_api() {
        $this->routes['/users/me/sender-profile'] = $this->json(200, $this->profile('sp-invented-2', 'Depozit Fara Cont'));
        $result = $this->handler()->get_quotes_for_order($this->order(809, array('payment_method' => 'cod', 'total' => '20'))->get_id());
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Cash on delivery needs an IBAN', $result['message']);
        $this->assertStringContainsString('"Depozit Fara Cont"', $result['message']);
        $this->assertNull($this->sent('/public/awb/quotes'));
    }

    public function test_a_prepaid_order_quotes_on_a_profile_without_an_iban() {
        $this->routes['/users/me/sender-profile'] = $this->json(200, $this->profile('sp-invented-2', 'Depozit Fara Cont'));
        $this->assertArrayNotHasKey('cod', $this->service_for($this->order(810, array('payment_method' => 'bacs'))));
    }

    // Ingardena, 03/12: the newest profile had no IBAN, the default one did
    public function test_the_default_profile_is_quoted_not_the_newest() {
        $this->routes['/users/me/sender-profile'] = $this->json(200, array(
            $this->profile('sp-newest', 'Depozit Nou'),
            $this->profile('sp-default', 'Magazin Exemplu SRL', 'RO49AAAA1B31007593840000'),
        ));
        update_option('livraria_default_sender_profile_id', 'sp-default');
        $service = $this->service_for($this->order(811, array('payment_method' => 'cod', 'total' => '20')));
        $this->assertSame('RO49AAAA1B31007593840000', $service['cod']['bankAccount']);
        $this->assertSame('sp-default', $this->sent('/public/awb/quotes')['sender']['profileId']);
    }

    public function test_the_panel_choice_wins_over_the_default() {
        $this->routes['/users/me/sender-profile'] = $this->json(200, array(
            $this->profile('sp-default', 'Magazin Exemplu SRL', 'RO49AAAA1B31007593840000'),
            $this->profile('sp-chosen', 'Depozit Ales', 'RO00XXXX0000000000000000'),
        ));
        update_option('livraria_default_sender_profile_id', 'sp-default');
        $service = $this->service_for($this->order(812), array('cod_amount' => 30, 'sender_profile_id' => 'sp-chosen'));
        $this->assertSame('RO00XXXX0000000000000000', $service['cod']['bankAccount']);
        $this->assertSame('sp-chosen', $this->sent('/public/awb/quotes')['sender']['profileId']);
    }

    public function test_an_unknown_default_falls_back_to_the_first_profile() {
        $this->assertSame('a', Livraria_Order_Handler::pick_sender_profile(array(array('id' => 'a'), array('id' => 'b')), 'gone')['id']);
        $this->assertSame('b', Livraria_Order_Handler::pick_sender_profile(array(array('id' => 'a'), array('id' => 'b')), 'b')['id']);
        $this->assertNull(Livraria_Order_Handler::pick_sender_profile(array(), 'b'));
    }
}
