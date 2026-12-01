<?php
/**
 * Payment methods on the site: setting, customer's choice, MoneyType, saved cards (ТЗ этап 7б).
 *
 * @package Paynet_WC
 */

use PHPUnit\Framework\TestCase;

/**
 * Methods tests.
 */
final class MethodsTest extends TestCase {

	public function test_parse_all_and_unknown_is_empty() {
		$this->assertSame( array(), Paynet_WC_Methods::parse( 'all' ) );
		$this->assertSame( array(), Paynet_WC_Methods::parse( '' ) );
		$this->assertSame( array(), Paynet_WC_Methods::parse( 'applepay,qiwi' ) );
	}

	public function test_parse_keeps_display_order_and_drops_duplicates() {
		$this->assertSame( array( 'card', 'mia' ), Paynet_WC_Methods::parse( 'mia, CARD,mia' ) );
		$this->assertSame( array( 'card', 'paynet', 'mia', 'cashinvoice' ), Paynet_WC_Methods::parse( array( 'cashinvoice', 'mia', 'paynet', 'card' ) ) );
	}

	public function test_to_setting() {
		$this->assertSame( 'all', Paynet_WC_Methods::to_setting( 'all', array( 'card' ) ) );
		$this->assertSame( 'card,mia', Paynet_WC_Methods::to_setting( 'select', array( 'mia', 'card' ) ) );
		$this->assertNull( Paynet_WC_Methods::to_setting( 'select', array() ), 'at least one' );
		$this->assertNull( Paynet_WC_Methods::to_setting( 'select', array( 'bogus' ) ) );
	}

	public function test_resolve_all_one_and_many() {
		$this->assertSame( 'all', Paynet_WC_Methods::resolve( 'all', 'mia' ), 'all ignores a posted value' );
		$this->assertSame( 'mia', Paynet_WC_Methods::resolve( 'mia', '' ), 'one method — no choice' );
		$this->assertSame( 'mia', Paynet_WC_Methods::resolve( 'mia', 'card' ), 'one method — posted value ignored' );
		$this->assertSame( 'mia', Paynet_WC_Methods::resolve( 'card,mia', 'mia' ) );
		$this->assertSame( 'card', Paynet_WC_Methods::resolve( 'card,mia', '' ), 'nothing posted → first' );
		$this->assertSame( 'card', Paynet_WC_Methods::resolve( 'card,mia', 'paynet' ), 'not offered → first' );
		$this->assertSame( 'paynet', Paynet_WC_Methods::resolve( 'mia,paynet', 'x' ), 'first in display order' );
	}

	public function test_money_type() {
		$this->assertSame( 'All', Paynet_WC_Methods::money_type( 'all' ) );
		$this->assertSame( 'All', Paynet_WC_Methods::money_type( '' ), 'order created before 7б' );
		$this->assertSame( 'Card', Paynet_WC_Methods::money_type( 'card' ) );
		$this->assertSame( 'Paynet', Paynet_WC_Methods::money_type( 'paynet' ) );
		$this->assertSame( 'MIA', Paynet_WC_Methods::money_type( 'mia' ) );
		$this->assertSame( 'CashInvoice', Paynet_WC_Methods::money_type( 'cashinvoice' ) );
	}

	public function test_saved_cards_only_for_all_and_cards() {
		$this->assertTrue( Paynet_WC_Methods::allows_cards( '' ) );
		$this->assertTrue( Paynet_WC_Methods::allows_cards( 'all' ) );
		$this->assertTrue( Paynet_WC_Methods::allows_cards( 'card' ) );
		$this->assertFalse( Paynet_WC_Methods::allows_cards( 'mia' ) );
		$this->assertFalse( Paynet_WC_Methods::allows_cards( 'paynet' ) );
		$this->assertFalse( Paynet_WC_Methods::allows_cards( 'cashinvoice' ) );
	}

	public function test_icons() {
		$this->assertSame( array( 'visa', 'mastercard', 'applepay', 'googlepay' ), Paynet_WC_Methods::icons( 'card' ) );
		$this->assertSame( array( 'cashinvoice' ), Paynet_WC_Methods::icons( 'cashinvoice' ) );
		$this->assertSame( array(), Paynet_WC_Methods::icons( 'all' ) );
	}
}
