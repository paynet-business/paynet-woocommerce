// Stage 7б — payment methods on the site and the plugin's own icons (ТЗ этап 7б, decisions 20–23.11.2026).
// Titles start with S7-n (stage checks outside the ТЗ scenario list, as S2-n / S6-n). Real test API: All, Card (paid), MIA (order created; the MIA QR is broken on the test
// environment, so it is not paid). Paynet wallet and Cash Invoice are not enabled on the test sale area → mocks.
const { test, expect } = require( '@playwright/test' );
const h = require( './helpers' );

let ids;
const SETTINGS = '/wp-admin/admin.php?page=wc-settings&tab=checkout&section=paynet_wc';
const PAY_TIMEOUT = 240000;
const MOCK_LINK = 'https://test.paynet.md/e2e-mock-payment';
const CARD_ICONS = [ 'Visa', 'Mastercard', 'Apple Pay', 'Google Pay' ];
const ALL4 = 'card,paynet,mia,cashinvoice';

const BASE = () => ( {
	enabled: 'yes',
	mode: 'test',
	test_username: h.TEST_CREDS.username,
	test_password: h.TEST_CREDS.password,
	test_sale_area: h.TEST_CREDS.saleArea,
	test_notify_key: h.NOTIFY_KEY,
	debug: 'yes',
	saved_cards: 'yes',
	icons: [ 'visa', 'mastercard', 'applepay', 'googlepay' ],
	icon_replace: [],
	methods: 'all',
	title: 'Card, Apple Pay, Google Pay (Paynet)', // Old default: shown as the new default "Online payment".
	description: 'You will be redirected to the secure Paynet payment page.',
} );

const asGuest = async ( page ) => {
	await page.context().clearCookies();
};
// Icon alts; used with expect.poll — Blocks renders the payment method after the page loads.
const alts = ( loc ) => loc.evaluateAll( ( imgs ) => imgs.map( ( i ) => i.alt ) );
const loadedAll = ( loc ) => loc.evaluateAll( ( imgs ) => imgs.every( ( i ) => i.complete && i.naturalWidth > 0 ) );

// Paynet wallet / Cash Invoice: the test sale area answers 400, so the order creation is mocked once.
async function mockCreate( request, page ) {
	await h.setMocks( request, [ {
		method: 'POST',
		path: '/api/order',
		status: 200,
		body: { paymentId: 900000000 + Math.floor( Math.random() * 99999 ), paymentLink: MOCK_LINK },
		times: 1,
	} ] );
	await page.route( '**/e2e-mock-payment**', ( route ) => route.fulfill( { contentType: 'text/html', body: '<h1>Paynet page (E2E mock)</h1>' } ) );
}

async function classic( page ) {
	await page.goto( '/?page_id=' + ids.classic_checkout );
	await h.waitUnblocked( page );
	await page.locator( '#payment_method_paynet_wc' ).check().catch( () => {} );
	await h.waitUnblocked( page );
}

async function blocks( page ) {
	await page.goto( '/?page_id=' + ids.blocks_checkout );
	await page.waitForSelector( '.wc-block-checkout', { timeout: 30000 } );
	const radio = page.locator( '#radio-control-wc-payment-method-options-paynet_wc' );
	if ( ( await radio.count() ) && ( await radio.isVisible() ) ) {
		await radio.check();
	}
}

test.beforeEach( async ( { request } ) => {
	ids = ids || ( await h.setup( request ) );
	await h.setMocks( request, [] );
	await h.setOptions( request, { paynet_wc_settings: BASE(), WPLANG: '', woocommerce_checkout_page_id: ids.classic_checkout } );
} );

test.afterAll( async ( { request } ) => {
	await h.setMocks( request, [] ).catch( () => {} );
	await h.setOptions( request, { paynet_wc_settings: BASE() } ).catch( () => {} );
	if ( ids ) {
		await h.clearCards( request, ids.customer ).catch( () => {} );
	}
} );

test( 'S7-1 Settings: "All" by default, "Choose" needs at least one method, the choice is saved', async ( { page, request } ) => {
	await page.goto( SETTINGS );
	const mode = ( v ) => page.locator( `input[name="woocommerce_paynet_wc_methods_mode"][value="${ v }"]` );
	const box = ( v ) => page.locator( `input[name="woocommerce_paynet_wc_methods[]"][value="${ v }"]` );
	await expect( mode( 'all' ) ).toBeChecked();
	await expect( box( 'card' ) ).toBeDisabled();
	await expect( page.locator( '.paynet-wc-methods-setting' ) ).toContainText( 'Cards, Apple Pay, Google Pay' );
	await expect( page.locator( '.paynet-wc-methods-setting' ) ).toContainText( 'Cash Invoice' );

	// "Choose" with nothing ticked → error, "All" kept.
	await mode( 'select' ).check();
	await expect( box( 'card' ) ).toBeEnabled();
	await Promise.all( [ page.waitForNavigation(), page.click( 'button[name="save"]' ) ] );
	await expect( page.getByText( 'choose at least one method' ) ).toBeVisible();
	expect( ( await h.helperState( request ) ).gateway.settings.methods ).toBe( 'all' );

	// Cards + MIA.
	await mode( 'select' ).check();
	await box( 'mia' ).check();
	await box( 'card' ).check();
	await Promise.all( [ page.waitForNavigation(), page.click( 'button[name="save"]' ) ] );
	expect( ( await h.helperState( request ) ).gateway.settings.methods ).toBe( 'card,mia' );
	await expect( box( 'card' ) ).toBeChecked();
	await expect( box( 'mia' ) ).toBeChecked();
	await expect( box( 'paynet' ) ).not.toBeChecked();

	// Back to "All".
	await mode( 'all' ).check();
	await Promise.all( [ page.waitForNavigation(), page.click( 'button[name="save"]' ) ] );
	expect( ( await h.helperState( request ) ).gateway.settings.methods ).toBe( 'all' );
} );

test( 'S7-2 "All": one "Online payment" line with icons, no choice; MoneyType All (real API)', async ( { page, request } ) => {
	test.setTimeout( 180000 );
	await asGuest( page );
	await h.addToCart( page, ids.product );

	await classic( page );
	const li = page.locator( 'li.payment_method_paynet_wc' );
	await expect( li ).toContainText( 'Online payment' );
	await expect.poll( () => alts( li.locator( '> label img.paynet-wc-icon' ) ) ).toEqual( CARD_ICONS );
	expect( await loadedAll( li.locator( 'img.paynet-wc-icon' ) ) ).toBe( true );
	await expect( page.locator( 'input[name="paynet_wc_method"]' ) ).toHaveCount( 0 );

	await blocks( page );
	await expect( page.getByText( 'Online payment' ).first() ).toBeVisible();
	await expect.poll( () => alts( page.locator( '.paynet-wc-label img.paynet-wc-icon' ) ) ).toEqual( CARD_ICONS );
	await expect( page.locator( 'input[name="paynet_wc_method"]' ) ).toHaveCount( 0 );

	await h.classicPlaceOrder( page, ids, { email: 'e2e-7b-all@example.com' } );
	await page.waitForURL( /paynet\.md/, { timeout: 60000 } );
	const sent = await h.lastOrderRequest( request );
	expect( sent.body.MoneyType ).toBe( 'All' );
	const o = await h.order( request, await h.latestOrder( request ) );
	expect( o.meta._paynet_method ).toBe( 'all' );
} );

test( 'S7-3 One method "Cards": one line with the card icons, no choice; MoneyType Card, paid on the test API', async ( { page, request } ) => {
	test.setTimeout( PAY_TIMEOUT );
	await h.setOptions( request, { paynet_wc_settings: { methods: 'card', icons: [ 'visa' ] } } );
	await asGuest( page );
	await h.addToCart( page, ids.product );

	await classic( page );
	const li = page.locator( 'li.payment_method_paynet_wc' );
	await expect( li ).toContainText( 'Online payment' );
	await expect.poll( () => alts( li.locator( 'img.paynet-wc-icon' ) ), { message: 'method icons, not the "Icons" setting' } ).toEqual( CARD_ICONS );
	await expect( page.locator( 'input[name="paynet_wc_method"]' ) ).toHaveCount( 0 );

	await blocks( page );
	await expect.poll( () => alts( page.locator( '.paynet-wc-label img.paynet-wc-icon' ) ) ).toEqual( CARD_ICONS );

	await h.classicPlaceOrder( page, ids, { email: 'e2e-7b-card@example.com' } );
	await page.waitForURL( /paynet\.md/, { timeout: 60000 } );
	const id = await h.latestOrder( request );
	expect( ( await h.lastOrderRequest( request ) ).body.MoneyType ).toBe( 'Card' );
	await h.payOnPaynet( page );
	await page.waitForURL( /order-received|paynet_return/, { timeout: 120000 } ).catch( () => {} );
	await h.waitFor( async () => 'processing' === ( await h.runChecks( request, id ) ).status, { timeout: 120000, message: 'order paid' } );
	const o = await h.order( request, id );
	expect( o.meta._paynet_method ).toBe( 'card' );
} );

test( 'S7-4 One method "MIA": MIA icon only; MoneyType MIA, the Paynet page opens (real API)', async ( { page, request } ) => {
	test.setTimeout( 180000 );
	await h.setOptions( request, { paynet_wc_settings: { methods: 'mia' } } );
	await asGuest( page );
	await h.addToCart( page, ids.product );

	await classic( page );
	await expect.poll( () => alts( page.locator( 'li.payment_method_paynet_wc img.paynet-wc-icon' ) ) ).toEqual( [ 'MIA' ] );
	await blocks( page );
	await expect.poll( () => alts( page.locator( '.paynet-wc-label img.paynet-wc-icon' ) ) ).toEqual( [ 'MIA' ] );

	await h.classicPlaceOrder( page, ids, { email: 'e2e-7b-mia@example.com' } );
	await page.waitForURL( /paynet\.md/, { timeout: 60000 } );
	const sent = await h.lastOrderRequest( request );
	expect( sent.body.MoneyType ).toBe( 'MIA' );
	await page.waitForLoadState( 'networkidle', { timeout: 15000 } ).catch( () => {} );
	await page.waitForTimeout( 3000 ); // Recorded in the stage video: the Paynet page in MIA mode.
	test.info().annotations.push( { type: 'MIA page', description: page.url() } );
} );

test( 'S7-5 Two or more methods, classic: list with own icons, first preselected; Paynet wallet → MoneyType Paynet (mock)', async ( { page, request } ) => {
	test.setTimeout( 180000 );
	await h.setOptions( request, { paynet_wc_settings: { methods: ALL4 } } );
	await asGuest( page );
	await h.addToCart( page, ids.product );
	await classic( page );

	const li = page.locator( 'li.payment_method_paynet_wc' );
	await expect( li.locator( '> label img.paynet-wc-icon' ), 'no icons on the title row' ).toHaveCount( 0 );
	const radios = page.locator( 'input[name="paynet_wc_method"]' );
	await expect( radios ).toHaveCount( 4 );
	expect( await radios.evaluateAll( ( r ) => r.map( ( x ) => x.value ) ) ).toEqual( [ 'card', 'paynet', 'mia', 'cashinvoice' ] );
	await expect( radios.first() ).toBeChecked();
	const labels = await page.locator( '.paynet-wc-method-label' ).allTextContents();
	expect( labels ).toEqual( [ 'Cards, Apple Pay, Google Pay', 'Paynet wallet', 'MIA', 'Cash Invoice' ] );
	await expect.poll( () => alts( page.locator( '.paynet-wc-method-card img' ) ) ).toEqual( CARD_ICONS );
	await expect.poll( () => alts( page.locator( '.paynet-wc-method-paynet img' ) ) ).toEqual( [ 'Paynet' ] );
	await expect.poll( () => alts( page.locator( '.paynet-wc-method-mia img' ) ) ).toEqual( [ 'MIA' ] );
	await expect.poll( () => alts( page.locator( '.paynet-wc-method-cashinvoice img' ) ) ).toEqual( [ 'Cash Invoice' ] );
	expect( await loadedAll( page.locator( '.paynet-wc-methods img' ) ) ).toBe( true );

	// The choice survives a re-render of the payment section (update_checkout).
	await page.locator( 'input[name="paynet_wc_method"][value="paynet"]' ).check();
	await page.evaluate( () => window.jQuery( document.body ).trigger( 'update_checkout' ) );
	await h.waitUnblocked( page );
	await expect( page.locator( 'input[name="paynet_wc_method"][value="paynet"]' ) ).toBeChecked();

	await mockCreate( request, page );
	await h.classicPlaceOrder( page, ids, { email: 'e2e-7b-paynet@example.com', method: 'paynet' } );
	await page.waitForURL( /e2e-mock-payment/, { timeout: 60000 } );
	expect( ( await h.lastOrderRequest( request ) ).body.MoneyType ).toBe( 'Paynet' );
	const o = await h.order( request, await h.latestOrder( request ) );
	expect( o.meta._paynet_method ).toBe( 'paynet' );
} );

test( 'S7-6 Two or more methods, Blocks: the same list; Cash Invoice → MoneyType CashInvoice (mock)', async ( { page, request } ) => {
	test.setTimeout( 180000 );
	await h.setOptions( request, { paynet_wc_settings: { methods: ALL4 } } );
	await asGuest( page );
	await h.addToCart( page, ids.product );
	await blocks( page );

	await expect( page.locator( '.paynet-wc-label img' ), 'no icons next to the title' ).toHaveCount( 0 );
	const radios = page.locator( 'input[name="paynet_wc_method"]' );
	await expect( radios ).toHaveCount( 4 );
	await expect( radios.first() ).toBeChecked();
	await expect.poll( () => alts( page.locator( '.paynet-wc-method-card img' ) ) ).toEqual( CARD_ICONS );
	await expect.poll( () => alts( page.locator( '.paynet-wc-method-cashinvoice img' ) ) ).toEqual( [ 'Cash Invoice' ] );

	await mockCreate( request, page );
	await h.blocksPlaceOrder( page, ids, { email: 'e2e-7b-cash@example.com', method: 'cashinvoice' } );
	await page.waitForURL( /e2e-mock-payment/, { timeout: 60000 } );
	expect( ( await h.lastOrderRequest( request ) ).body.MoneyType ).toBe( 'CashInvoice' );
	const o = await h.order( request, await h.latestOrder( request ) );
	expect( o.meta._paynet_method ).toBe( 'cashinvoice' );
} );

test( 'S7-7 Saved cards only under "Cards": hidden for MIA, no CardLinkHash sent (classic and Blocks)', async ( { page, request } ) => {
	test.setTimeout( 180000 );
	await h.setOptions( request, { paynet_wc_settings: { methods: 'card,mia' } } );
	await h.clearCards( request, ids.customer );
	await h.addCard( request, ids.customer, { hash: 'e2e-7b-visa', last4: '4242' } );
	await h.addCard( request, ids.customer, { hash: 'e2e-7b-mc', last4: '5454', type: 'mastercard' } );
	await asGuest( page );
	await h.login( page );
	await h.addToCart( page, ids.product );

	// Blocks.
	await blocks( page );
	const bCards = page.locator( '.paynet-wc-method-card .paynet-wc-cards' );
	await expect( bCards ).toBeVisible();
	await expect( bCards ).toContainText( '4242' );
	await page.locator( 'input[name="paynet_wc_method"][value="mia"]' ).check();
	await expect( page.locator( '.paynet-wc-cards' ) ).toHaveCount( 0 );

	// Classic.
	await classic( page );
	const cCards = page.locator( '.paynet-wc-method-card .paynet-wc-cards' );
	await expect( cCards ).toBeVisible();
	await page.locator( 'input[name="paynet_wc_method"][value="mia"]' ).check();
	await expect( cCards ).toBeHidden();
	await page.locator( 'input[name="paynet_wc_method"][value="card"]' ).check();
	await expect( cCards ).toBeVisible();
	await page.locator( 'input[name="paynet_wc_method"][value="mia"]' ).check();

	await h.classicPlaceOrder( page, ids, { email: 'e2e-customer@example.com', method: 'mia' } );
	await page.waitForURL( /paynet\.md/, { timeout: 60000 } );
	const sent = await h.lastOrderRequest( request );
	expect( sent.body.MoneyType ).toBe( 'MIA' );
	expect( sent.body.CardLinkHash, 'no saved card with MIA' ).toBeUndefined();
} );

test( 'S7-8 Pay again with another method → new attempt with a new Order; same method → same link', async ( { page, request } ) => {
	test.setTimeout( 180000 );
	await h.setOptions( request, { paynet_wc_settings: { methods: 'card,mia' } } );
	const c = await h.createOrder( request, { product_id: ids.virtual } );

	await page.goto( c.pay_url );
	await page.locator( 'input[name="paynet_wc_method"][value="card"]' ).check();
	await page.click( '#place_order' );
	await page.waitForURL( /paynet\.md/, { timeout: 60000 } );
	const first = await h.order( request, c.id );
	expect( first.meta._paynet_method ).toBe( 'card' );
	expect( ( await h.lastOrderRequest( request ) ).body.MoneyType ).toBe( 'Card' );

	await page.goto( c.pay_url );
	await page.locator( 'input[name="paynet_wc_method"][value="mia"]' ).check();
	await page.click( '#place_order' );
	await page.waitForURL( /paynet\.md/, { timeout: 60000 } );
	const second = await h.order( request, c.id );
	expect( second.meta._paynet_method ).toBe( 'mia' );
	expect( ( await h.lastOrderRequest( request ) ).body.MoneyType ).toBe( 'MIA' );
	expect( second.meta._paynet_order, 'new Order' ).not.toBe( first.meta._paynet_order );
	expect( Number( second.meta._paynet_attempt ) ).toBe( Number( first.meta._paynet_attempt ) + 1 );

	await page.goto( c.pay_url );
	await page.locator( 'input[name="paynet_wc_method"][value="mia"]' ).check();
	await page.click( '#place_order' );
	await page.waitForURL( /paynet\.md/, { timeout: 60000 } );
	expect( page.url(), 'unchanged order and method → the saved link' ).toBe( second.meta._paynet_payment_link );
	expect( ( await h.order( request, c.id ) ).meta._paynet_order ).toBe( second.meta._paynet_order );
} );

test( 'S7-9 Replace an icon with an image from the media library; "Restore" brings the plugin icon back', async ( { page, request, browser } ) => {
	test.setTimeout( 180000 );
	const att = await ( await request.post( '/?rest_route=/paynet-e2e/v1/attachment' ) ).json();
	expect( att.id ).toBeGreaterThan( 0 );
	await h.setOptions( request, { paynet_wc_settings: { icon_replace: { visa: att.id } } } );

	// Settings: the replaced preview and "Restore".
	await page.goto( SETTINGS );
	const row = page.locator( '.paynet-wc-icon-replace tr[data-icon="visa"]' );
	await expect( row.locator( 'img' ) ).toHaveAttribute( 'src', att.url );
	await expect( row.locator( '.paynet-wc-icon-reset' ) ).toBeVisible();
	await expect( page.locator( '.paynet-wc-icon-replace tr[data-icon="mastercard"] .paynet-wc-icon-reset' ) ).toBeHidden();

	// Checkout: the merchant's image instead of Visa (classic and Blocks), other icons unchanged.
	const guest = await browser.newContext( { baseURL: test.info().project.use.baseURL, storageState: { cookies: [], origins: [] } } );
	const shopper = await guest.newPage();
	await h.addToCart( shopper, ids.product );
	await classic( shopper );
	const cVisa = shopper.locator( 'li.payment_method_paynet_wc img.paynet-wc-icon-visa' );
	await expect( cVisa ).toHaveAttribute( 'src', att.url );
	await expect( cVisa ).toHaveClass( /paynet-wc-icon-custom/ );
	await expect( shopper.locator( 'li.payment_method_paynet_wc img.paynet-wc-icon-mastercard' ) ).toHaveAttribute( 'src', /assets\/images\/mastercard\.svg/ );
	await blocks( shopper );
	await expect( shopper.locator( '.paynet-wc-label img.paynet-wc-icon-visa' ) ).toHaveAttribute( 'src', att.url );
	await guest.close();

	// "Restore" + Save → the plugin's Visa again.
	await row.locator( '.paynet-wc-icon-reset' ).click();
	await expect( row.locator( 'img' ) ).toHaveAttribute( 'src', /assets\/images\/visa\.svg/ );
	await Promise.all( [ page.waitForNavigation(), page.click( 'button[name="save"]' ) ] );
	const replace = ( await h.helperState( request ) ).gateway.settings.icon_replace;
	expect( replace && replace.visa ).toBeFalsy();
} );
