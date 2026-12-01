<?php
/**
 * Paynet payment gateway: settings (ТЗ разд. 5), availability and process_payment (ТЗ разд. 7.1).
 *
 * @package Paynet_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Paynet gateway.
 */
class Paynet_WC_Gateway extends WC_Payment_Gateway {

	/**
	 * Gateway ID. Differs from the old plugin's ID so their settings never collide.
	 */
	const ID = 'paynet_wc';

	/**
	 * Option that stores the test-mode order-number salt (ТЗ разд. 6).
	 */
	const SALT_OPTION = 'paynet_wc_test_salt';

	/**
	 * Icons bundled in assets/images/{id}.svg (ТЗ этап 7б; replaces [Пр6-2]). Apple Pay and Google Pay are the
	 * official marks — the files must not be changed (Apple and Google brand rules).
	 */
	const ICONS = array(
		'visa'        => 'Visa',
		'mastercard'  => 'Mastercard',
		'applepay'    => 'Apple Pay',
		'googlepay'   => 'Google Pay',
		'paynet'      => 'Paynet',
		'mia'         => 'MIA',
		'cashinvoice' => 'Cash Invoice',
	);

	/**
	 * Icons shown by default in the "all methods" mode.
	 */
	const ICONS_DEFAULT = array( 'visa', 'mastercard', 'applepay', 'googlepay' );

	/**
	 * Default titles of earlier versions: a title still equal to one of them was not changed by the merchant
	 * and follows the current default ([Пр6-6], Р6-3). RU/RO — how the old default was saved on a RU/RO site.
	 */
	const OLD_DEFAULT_TITLES = array( 'Online payment', 'Card, Apple Pay, Google Pay (Paynet)', 'Карта, Apple Pay, Google Pay (Paynet)', 'Card, Apple Pay, Google Pay', 'Карта, Apple Pay, Google Pay', 'Оплата онлайн', 'Plată online', 'Achitare online' );

	/**
	 * Field with the customer's choice of method (classic form and Blocks payment data, both arrive in $_POST).
	 */
	const METHOD_FIELD = 'paynet_wc_method';

	/**
	 * Public test credentials of the shared test account (docs.paynet.md → Quick start).
	 */
	const TEST_CREDENTIALS = array(
		'username'   => '771064',
		'password'   => 'sLgMnGWJ',
		'sale_area'  => 'onlidocumentation_md',
		'notify_key' => 'D9873689-E5F8-4272-A67F-0D8BA3F9BAA7',
	);

	/**
	 * Payment processor.
	 *
	 * @var Paynet_WC_Payment|null
	 */
	private $payments = null;

	/**
	 * Logger.
	 *
	 * @var WC_Logger_Interface|null
	 */
	private $logger = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = self::ID;
		$this->has_fields         = true; // Method choice and saved cards (payment_fields prints only what applies).
		$this->method_title       = __( 'Paynet', 'paynet-for-woocommerce' );
		$this->method_description = __( 'Payments through the Paynet payment page: cards, Apple Pay, Google Pay, Paynet wallet, MIA, Cash Invoice.', 'paynet-for-woocommerce' );
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();

		if ( 'yes' === $this->get_option( 'saved_cards', 'no' ) ) {
			$this->supports[] = 'tokenization'; // Shows "My account → Payment methods" (ТЗ разд. 9б).
		}

		// A title / description left at the English default follows the site language ([Пр6-6]).
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		if ( in_array( $this->title, self::OLD_DEFAULT_TITLES, true ) ) {
			$this->title = __( 'Online payment', 'paynet-for-woocommerce' );
			// The settings field shows the same (current default in the site language), not the stored old value;
			// saving stores it, and it still counts as the default.
			$this->settings['title'] = $this->title;
		}
		if ( 'You will be redirected to the secure Paynet payment page.' === $this->description ) {
			$this->description = __( 'You will be redirected to the secure Paynet payment page.', 'paynet-for-woocommerce' );
		}
		$this->enabled     = $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
	}

	/**
	 * Whether test mode is on.
	 *
	 * @return bool
	 */
	public function is_test_mode() {
		return 'live' !== $this->get_option( 'mode', 'test' );
	}

	/**
	 * Current mode.
	 *
	 * @return string test|live
	 */
	public function mode() {
		return $this->is_test_mode() ? 'test' : 'live';
	}

	/**
	 * Credential of a mode: username, password, sale_area, notify_key.
	 *
	 * @param string      $name Name.
	 * @param string|null $mode Mode (null = current).
	 * @return string
	 */
	public function credential( $name, $mode = null ) {
		$mode = null === $mode ? $this->mode() : $mode;
		return trim( (string) $this->get_option( $mode . '_' . $name, '' ) );
	}

	/**
	 * Login, password and SaleArea of the current mode are filled.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return '' !== $this->credential( 'username' ) && '' !== $this->credential( 'password' ) && '' !== $this->credential( 'sale_area' );
	}

	/**
	 * API client for a mode.
	 *
	 * @param string|null $mode Mode (null = current).
	 * @return Paynet_WC_Api
	 */
	public function api( $mode = null ) {
		$mode = null === $mode ? $this->mode() : $mode;
		return new Paynet_WC_Api( 'test' === $mode, $this->credential( 'username', $mode ), $this->credential( 'password', $mode ), array( $this, 'log' ) );
	}

	/**
	 * Payment processor.
	 *
	 * @return Paynet_WC_Payment
	 */
	public function payments() {
		if ( null === $this->payments ) {
			$this->payments = new Paynet_WC_Payment( $this );
		}
		return $this->payments;
	}

	/**
	 * Orders of the old plugin (ТЗ разд. 11).
	 *
	 * @return Paynet_WC_Legacy
	 */
	public function legacy() {
		return new Paynet_WC_Legacy( $this );
	}

	/**
	 * Saved cards.
	 *
	 * @return Paynet_WC_Cards
	 */
	public function cards() {
		return new Paynet_WC_Cards( $this );
	}

	/**
	 * Methods chosen in "Payment methods on the site"; [] = all methods Paynet has enabled (ТЗ этап 7б).
	 *
	 * @return string[]
	 */
	public function methods() {
		return Paynet_WC_Methods::parse( $this->get_option( 'methods', Paynet_WC_Methods::ALL ) );
	}

	/**
	 * Method names for customers.
	 *
	 * @return string[]
	 */
	public static function method_labels() {
		return array(
			'card'        => __( 'Cards, Apple Pay, Google Pay', 'paynet-for-woocommerce' ),
			'paynet'      => __( 'Paynet wallet', 'paynet-for-woocommerce' ),
			'mia'         => __( 'MIA', 'paynet-for-woocommerce' ),
			'cashinvoice' => __( 'Cash Invoice', 'paynet-for-woocommerce' ),
		);
	}

	/**
	 * Methods the customer chooses from (two or more chosen in the settings), else []:
	 * [ [ 'id', 'label', 'icons' => [...] ] ].
	 *
	 * @return array[]
	 */
	public function checkout_methods() {
		$ids = $this->methods();
		if ( count( $ids ) < 2 ) {
			return array();
		}
		$labels = self::method_labels();
		$out    = array();
		foreach ( $ids as $id ) {
			$out[] = array(
				'id'    => $id,
				'label' => $labels[ $id ],
				'icons' => $this->icons_list( Paynet_WC_Methods::icons( $id ), 'method-' . $id ),
			);
		}
		return $out;
	}

	/**
	 * Saved cards are offered without a method choice: "all" or the only method is "cards".
	 *
	 * @return bool
	 */
	public function cards_without_choice() {
		$ids = $this->methods();
		return ! $ids || array( 'card' ) === $ids;
	}

	/**
	 * Method of the order from the customer's choice (classic form or Blocks payment data).
	 *
	 * @return string all|card|paynet|mia|cashinvoice
	 */
	public function posted_method() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout / pay-for-order nonce.
		$posted = isset( $_POST[ self::METHOD_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::METHOD_FIELD ] ) ) : '';
		return Paynet_WC_Methods::resolve( $this->get_option( 'methods', Paynet_WC_Methods::ALL ), $posted );
	}

	/**
	 * Description, the method choice and, for a logged-in customer with saved cards, the card list (ТЗ разд. 9б, этап 7б).
	 */
	public function payment_fields() {
		if ( $this->is_test_mode() ) {
			echo '<p class="paynet-wc-test-badge-wrap">' . wp_kses_post( self::test_badge() ) . '</p>';
		}
		parent::payment_fields();
		$cards   = is_user_logged_in() && ! is_add_payment_method_page();
		$methods = $this->checkout_methods();
		if ( ! $methods ) {
			if ( $cards && $this->cards_without_choice() ) {
				$this->cards()->render_list( get_current_user_id() );
			}
			return;
		}
		echo '<ul class="paynet-wc-methods">';
		foreach ( $methods as $i => $method ) {
			echo '<li class="paynet-wc-method paynet-wc-method-' . esc_attr( $method['id'] ) . ( 0 === $i ? ' is-selected' : '' ) . '"><label>';
			echo '<input type="radio" name="' . esc_attr( self::METHOD_FIELD ) . '" value="' . esc_attr( $method['id'] ) . '"' . ( 0 === $i ? ' checked' : '' ) . '> ';
			echo '<span class="paynet-wc-method-label">' . esc_html( $method['label'] ) . '</span>';
			echo $this->icons_html( $method['icons'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icons_html().
			echo '</label>';
			if ( 'card' === $method['id'] && $cards ) {
				$this->cards()->render_list( get_current_user_id() );
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Test mode notice for customers, a separate element so it can be styled (classic checkout; Blocks builds the same).
	 *
	 * @return string
	 */
	public static function test_badge() {
		return '<span class="paynet-wc-test-badge">' . esc_html__( 'TEST MODE: no real money is charged.', 'paynet-for-woocommerce' ) . '</span>';
	}

	/**
	 * Title names a single method although the customer chooses between two or more (settings hint, no auto-change).
	 *
	 * @return bool
	 */
	public function title_names_one_method() {
		return count( $this->methods() ) >= 2 && 1 === preg_match( '/card|apple\s*pay|google\s*pay|карт/iu', (string) $this->title );
	}

	/**
	 * Icon URL: the image the merchant chose in the media library, else the plugin's file.
	 *
	 * @param string $id Icon id.
	 * @return array{url:string,custom:bool}
	 */
	public function icon_source( $id ) {
		$replace = (array) $this->get_option( 'icon_replace', array() );
		if ( ! empty( $replace[ $id ] ) && function_exists( 'wp_get_attachment_url' ) ) {
			$url = wp_get_attachment_url( (int) $replace[ $id ] );
			if ( $url ) {
				return array(
					'url'    => (string) $url,
					'custom' => true,
				);
			}
		}
		return array(
			// ?ver= — after a plugin update browsers and site caches pick up changed icons (same file names).
			'url'    => is_readable( PAYNET_WC_DIR . 'assets/images/' . $id . '.svg' ) ? PAYNET_WC_URL . 'assets/images/' . $id . '.svg?ver=' . PAYNET_WC_VERSION : '',
			'custom' => false,
		);
	}

	/**
	 * Icons by id: [ [ 'id', 'label', 'url', 'custom' ] ].
	 *
	 * Filters: `paynet_wc_icon_url` ($url, $id) — URL of one icon; `paynet_wc_icons` ($icons, $context) — the list
	 * (context: 'title' or 'method-{id}').
	 *
	 * @param string[] $ids     Icon ids.
	 * @param string   $context Where the icons are shown.
	 * @return array[]
	 */
	public function icons_list( array $ids, $context ) {
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! isset( self::ICONS[ $id ] ) ) {
				continue;
			}
			$src = $this->icon_source( $id );
			$url = (string) apply_filters( 'paynet_wc_icon_url', $src['url'], $id );
			if ( '' !== $url ) {
				$out[] = array(
					'id'     => $id,
					'label'  => self::ICONS[ $id ],
					'url'    => $url,
					'custom' => $src['custom'] || $url !== $src['url'],
				);
			}
		}
		return (array) apply_filters( 'paynet_wc_icons', $out, $context );
	}

	/**
	 * Icons next to the title: "all" — the icons chosen in the "Icons" setting; one method — its icons;
	 * two or more — none (each method in the list has its own).
	 *
	 * @return array[]
	 */
	public function icons() {
		$ids = $this->methods();
		if ( ! $ids ) {
			$ids = array_values( (array) $this->get_option( 'icons' ) ); // Unset → default; none selected → ''.
		} elseif ( 1 === count( $ids ) ) {
			$ids = Paynet_WC_Methods::icons( $ids[0] );
		} else {
			$ids = array();
		}
		return $this->icons_list( array_filter( $ids, 'is_string' ), 'title' );
	}

	/**
	 * Icons markup.
	 *
	 * @param array[] $icons Icons.
	 * @return string
	 */
	public function icons_html( array $icons ) {
		$html = '';
		foreach ( $icons as $icon ) {
			$html .= sprintf(
				'<img class="paynet-wc-icon paynet-wc-icon-%1$s%4$s" src="%2$s" alt="%3$s" />',
				esc_attr( $icon['id'] ),
				esc_url( $icon['url'] ),
				esc_attr( $icon['label'] ),
				! empty( $icon['custom'] ) ? ' paynet-wc-icon-custom' : ''
			);
		}
		return '' !== $html ? '<span class="paynet-wc-icons">' . $html . '</span>' : '';
	}

	/**
	 * Icons next to the title (classic checkout).
	 *
	 * @return string
	 */
	public function get_icon() {
		return apply_filters( 'woocommerce_gateway_icon', $this->icons_html( $this->icons() ), $this->id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
	}

	/**
	 * Debug log (only when enabled; no personal data is passed here).
	 *
	 * @param string $message Message.
	 */
	public function log( $message ) {
		if ( 'yes' !== $this->get_option( 'debug', 'no' ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		if ( null === $this->logger ) {
			$this->logger = wc_get_logger();
		}
		$this->logger->info( (string) $message, array( 'source' => 'paynet-for-woocommerce' ) );
	}

	/**
	 * Callback URL. Same address as the old plugin, so nothing changes on Paynet's side (ТЗ разд. 11).
	 *
	 * @return string
	 */
	public static function callback_url() {
		return add_query_arg( 'wc-api', 'WC_Gateway_Paynet', home_url( '/' ) );
	}

	/**
	 * Current test salt; created on first use.
	 *
	 * @return int
	 */
	public static function get_salt() {
		$salt = (int) get_option( self::SALT_OPTION, 0 );
		if ( $salt < Paynet_WC_Order_Number::MIN_SALT ) {
			$salt = Paynet_WC_Order_Number::new_salt();
			update_option( self::SALT_OPTION, $salt, false );
		}
		return $salt;
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'             => array(
				'title'   => __( 'Enable', 'paynet-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Paynet', 'paynet-for-woocommerce' ),
				'default' => 'no',
			),
			'title'               => array(
				'title'       => __( 'Title for customers', 'paynet-for-woocommerce' ),
				'type'        => 'text',
				'default'     => __( 'Online payment', 'paynet-for-woocommerce' ),
				'description' => __( 'With several payment methods use a general title, for example "Online payment".', 'paynet-for-woocommerce' ),
			),
			'description'         => array(
				'title'   => __( 'Description', 'paynet-for-woocommerce' ),
				'type'    => 'textarea',
				'default' => __( 'You will be redirected to the secure Paynet payment page.', 'paynet-for-woocommerce' ),
			),
			'methods'             => array(
				'title'   => __( 'Payment methods on the site', 'paynet-for-woocommerce' ),
				'type'    => 'paynet_methods',
				'default' => Paynet_WC_Methods::ALL,
			),
			'icons'               => array(
				'title'       => __( 'Icons', 'paynet-for-woocommerce' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'options'     => self::ICONS,
				'default'     => self::ICONS_DEFAULT,
				'description' => __( 'Shown next to the title when "All methods Paynet has enabled for you" is selected. Show only the methods Paynet has enabled for your sale area. With chosen methods each method shows its own icons.', 'paynet-for-woocommerce' ),
			),
			'icon_replace'        => array(
				'title'   => __( 'Replace icons', 'paynet-for-woocommerce' ),
				'type'    => 'paynet_icons',
				'default' => array(),
			),
			'mode'                => array(
				'title'   => __( 'Mode', 'paynet-for-woocommerce' ),
				'type'    => 'select',
				'options' => array(
					'test' => __( 'Test', 'paynet-for-woocommerce' ),
					'live' => __( 'Live', 'paynet-for-woocommerce' ),
				),
				'default' => 'test',
			),
			'test_heading'        => array(
				'title' => __( 'Test credentials', 'paynet-for-woocommerce' ),
				'type'  => 'title',
			),
			'test_fill'           => array(
				'title' => '',
				'type'  => 'paynet_test_fill',
			),
			'test_username'       => array(
				'title' => __( 'API login', 'paynet-for-woocommerce' ),
				'type'  => 'text',
			),
			'test_password'       => array(
				'title' => __( 'API password', 'paynet-for-woocommerce' ),
				'type'  => 'password',
			),
			'test_sale_area'      => array(
				'title'       => __( 'SaleArea', 'paynet-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'One sale area — one website: order numbers and the notification address are tied to the sale area.', 'paynet-for-woocommerce' ),
			),
			'test_notify_key'     => array(
				'title' => __( 'Notification key', 'paynet-for-woocommerce' ),
				'type'  => 'password',
			),
			'live_heading'        => array(
				'title' => __( 'Live credentials', 'paynet-for-woocommerce' ),
				'type'  => 'title',
			),
			'live_username'       => array(
				'title' => __( 'API login', 'paynet-for-woocommerce' ),
				'type'  => 'text',
			),
			'live_password'       => array(
				'title' => __( 'API password', 'paynet-for-woocommerce' ),
				'type'  => 'password',
			),
			'live_sale_area'      => array(
				'title'       => __( 'SaleArea', 'paynet-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'One sale area — one website: order numbers and the notification address are tied to the sale area.', 'paynet-for-woocommerce' ),
			),
			'live_notify_key'     => array(
				'title' => __( 'Notification key', 'paynet-for-woocommerce' ),
				'type'  => 'password',
			),
			'connection'          => array(
				'title' => __( 'Connection', 'paynet-for-woocommerce' ),
				'type'  => 'paynet_check',
			),
			'other_heading'       => array(
				'title' => __( 'Notifications and options', 'paynet-for-woocommerce' ),
				'type'  => 'title',
			),
			'callback_url'        => array(
				'title' => __( 'Callback URL', 'paynet-for-woocommerce' ),
				'type'  => 'paynet_callback',
			),
			'test_salt'           => array(
				'title' => __( 'Test order-number salt', 'paynet-for-woocommerce' ),
				'type'  => 'paynet_salt',
			),
			'payment_window'      => array(
				'title'             => __( 'Payment window (minutes)', 'paynet-for-woocommerce' ),
				'type'              => 'number',
				'default'           => '60',
				'custom_attributes' => array(
					'min'  => (string) Paynet_WC_Order_Body::MIN_WINDOW_MINUTES,
					'step' => '1',
				),
				'description'       => __( 'Not longer than WooCommerce "Hold stock" — the shorter value is used. Minimum 10 minutes (Paynet does not accept a shorter payment window).', 'paynet-for-woocommerce' ),
			),
			'check_ip'            => array(
				'title'   => __( 'Notification IP check', 'paynet-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept notifications only from Paynet IP addresses (turn off behind CDN or proxy)', 'paynet-for-woocommerce' ),
				'default' => 'no',
			),
			'debug'               => array(
				'title'   => __( 'Debug log', 'paynet-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Write a debug log (WooCommerce → Status → Logs). No personal data is logged.', 'paynet-for-woocommerce' ),
				'default' => 'no',
			),
			'saved_cards'         => array(
				'title'   => __( 'Saved cards', 'paynet-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Let registered customers pay with saved cards. Enable only after Paynet turns on card saving for your sale area.', 'paynet-for-woocommerce' ),
				'default' => 'no',
			),
			'delete_on_uninstall' => array(
				'title'   => __( 'Uninstall', 'paynet-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Delete plugin data when the plugin is deleted: settings and saved cards in WordPress (cards stay saved in Paynet). Orders are not changed.', 'paynet-for-woocommerce' ),
				'default' => 'no',
			),
		);
	}

	/**
	 * "Payment methods on the site": all (default) or chosen methods, at least one (ТЗ этап 7б).
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_paynet_methods_html( $key, $data ) {
		$name   = $this->get_field_key( $key );
		$chosen = $this->methods();
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<fieldset class="paynet-wc-methods-setting">
					<label><input type="radio" name="<?php echo esc_attr( $name ); ?>_mode" value="all"<?php checked( ! $chosen ); ?> /> <?php esc_html_e( 'All methods Paynet has enabled for you', 'paynet-for-woocommerce' ); ?></label><br />
					<label><input type="radio" name="<?php echo esc_attr( $name ); ?>_mode" value="select"<?php checked( (bool) $chosen ); ?> /> <?php esc_html_e( 'Choose', 'paynet-for-woocommerce' ); ?></label>
					<div class="paynet-wc-methods-choice" style="margin:.5em 0 0 1.75em">
						<?php foreach ( self::method_labels() as $id => $label ) : ?>
							<label style="display:block;margin:.25em 0"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[]" value="<?php echo esc_attr( $id ); ?>"<?php checked( in_array( $id, $chosen, true ) ); ?> /> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
					</div>
					<p class="description"><?php esc_html_e( 'All: customers see one "Online payment" line and choose the method on the Paynet page. Choose: one method — one line without a choice; two or more — customers choose the method at checkout. Choose only methods Paynet has enabled for your sale area.', 'paynet-for-woocommerce' ); ?></p>
				</fieldset>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Save "Payment methods on the site": "Choose" with nothing ticked keeps the previous value.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Ticked methods.
	 * @return string
	 */
	public function validate_paynet_methods_field( $key, $value ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in process_admin_options().
		$mode    = isset( $_POST[ $this->get_field_key( $key ) . '_mode' ] ) ? sanitize_key( wp_unslash( $_POST[ $this->get_field_key( $key ) . '_mode' ] ) ) : 'all';
		$setting = Paynet_WC_Methods::to_setting( $mode, is_array( $value ) ? array_map( 'sanitize_key', $value ) : array() );
		if ( null === $setting ) {
			WC_Admin_Settings::add_error( __( 'Payment methods on the site: choose at least one method. The previous value is kept.', 'paynet-for-woocommerce' ) );
			return (string) $this->get_option( $key, Paynet_WC_Methods::ALL );
		}
		return $setting;
	}

	/**
	 * "Replace icons": for each icon — the current image, "Replace" (media library) and "Restore".
	 * Stored in the settings, so a plugin update does not undo it.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_paynet_icons_html( $key, $data ) {
		$name    = $this->get_field_key( $key );
		$replace = (array) $this->get_option( $key, array() );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<table class="paynet-wc-icon-replace widefat striped" style="max-width:40em">
					<tbody>
					<?php
					foreach ( self::ICONS as $id => $label ) :
						$src     = $this->icon_source( $id );
						$default = PAYNET_WC_URL . 'assets/images/' . $id . '.svg?ver=' . PAYNET_WC_VERSION;
						?>
						<tr data-icon="<?php echo esc_attr( $id ); ?>">
							<td style="width:9em"><?php echo esc_html( $label ); ?></td>
							<td style="width:7em"><img class="paynet-wc-icon-preview" src="<?php echo esc_url( $src['url'] ); ?>" data-default="<?php echo esc_url( $default ); ?>" alt="" style="height:24px;width:auto;max-width:6em" /></td>
							<td>
								<input type="hidden" name="<?php echo esc_attr( $name . '[' . $id . ']' ); ?>" value="<?php echo esc_attr( $src['custom'] ? (string) (int) $replace[ $id ] : '' ); ?>" class="paynet-wc-icon-id" />
								<button type="button" class="button paynet-wc-icon-choose"><?php esc_html_e( 'Replace', 'paynet-for-woocommerce' ); ?></button>
								<button type="button" class="button-link paynet-wc-icon-reset" <?php echo esc_attr( $src['custom'] ? '' : 'hidden' ); ?>><?php esc_html_e( 'Restore', 'paynet-for-woocommerce' ); ?></button>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description"><?php esc_html_e( 'Choose your own image from the media library (SVG or PNG; shown 24 px high). A plugin update does not change your choice.', 'paynet-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Save "Replace icons": only existing image attachments.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value [ icon id => attachment ID ].
	 * @return array
	 */
	public function validate_paynet_icons_field( $key, $value ) {
		$out = array();
		foreach ( (array) $value as $id => $attachment ) {
			$id         = sanitize_key( (string) $id );
			$attachment = absint( $attachment );
			// Any image type, SVG included (wp_attachment_is_image() rejects SVG; the site decides whether SVG uploads are allowed).
			if ( isset( self::ICONS[ $id ] ) && $attachment > 0 && 0 === strpos( (string) get_post_mime_type( $attachment ), 'image/' ) ) {
				$out[ $id ] = $attachment;
			}
		}
		return $out;
	}

	/**
	 * Read-only Callback URL with copy button and mode-specific hint.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_paynet_callback_html( $key, $data ) {
		$url  = self::callback_url();
		$hint = $this->is_test_mode()
			? __( 'In test mode you do not need to send this address and notifications do not arrive — see the test mode notice above.', 'paynet-for-woocommerce' )
			: __( 'Send this address to Paynet for your sale area — without it payment notifications are not sent.', 'paynet-for-woocommerce' );

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<input type="text" class="regular-input paynet-wc-copy-source" readonly value="<?php echo esc_attr( $url ); ?>" id="paynet-wc-callback-url" />
				<button type="button" class="button paynet-wc-copy" data-target="paynet-wc-callback-url"><?php esc_html_e( 'Copy', 'paynet-for-woocommerce' ); ?></button>
				<p class="description"><?php echo esc_html( $hint ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Read-only test salt with "Regenerate" button (test mode only).
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_paynet_salt_html( $key, $data ) {
		if ( ! $this->is_test_mode() ) {
			return '';
		}
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<input type="text" class="small-text" readonly value="<?php echo esc_attr( (string) self::get_salt() ); ?>" />
				<input type="hidden" name="paynet_wc_regenerate_salt" value="" class="paynet-wc-regenerate-flag" />
				<button type="button" class="button paynet-wc-regenerate-salt"><?php esc_html_e( 'Regenerate', 'paynet-for-woocommerce' ); ?></button>
				<p class="description"><?php esc_html_e( 'Added to order numbers in test mode so they do not collide with other users of the shared test account.', 'paynet-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * "Fill with test credentials" button (public test account, ТЗ разд. 5).
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_paynet_test_fill_html( $key, $data ) {
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"></th>
			<td class="forminp">
				<button type="button" class="button paynet-wc-test-fill" data-credentials="<?php echo esc_attr( (string) wp_json_encode( self::TEST_CREDENTIALS ) ); ?>"><?php esc_html_e( 'Fill with test credentials', 'paynet-for-woocommerce' ); ?></button>
				<p class="description"><?php esc_html_e( 'Public credentials of the shared Paynet test account (docs.paynet.md). Click "Save changes" afterwards.', 'paynet-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * "Check connection" button (ТЗ разд. 5): `/auth` with the values in the form.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_paynet_check_html( $key, $data ) {
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<button type="button" class="button paynet-wc-check" data-nonce="<?php echo esc_attr( wp_create_nonce( 'paynet_wc_check' ) ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"><?php esc_html_e( 'Check connection', 'paynet-for-woocommerce' ); ?></button>
				<span class="paynet-wc-check-result" aria-live="polite"></span>
				<p class="description"><?php esc_html_e( 'Signs in to the Paynet API of the selected mode with the login and password entered above (saving is not needed).', 'paynet-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * AJAX: check connection.
	 */
	public static function ajax_check_connection() {
		check_ajax_referer( 'paynet_wc_check', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'paynet-for-woocommerce' ) ), 403 );
		}
		$mode     = isset( $_POST['mode'] ) && 'live' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ? 'live' : 'test';
		$username = isset( $_POST['username'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['username'] ) ) ) : '';
		$password = isset( $_POST['password'] ) ? trim( (string) wp_unslash( $_POST['password'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Password is sent as is.
		if ( '' === $username || '' === $password ) {
			wp_send_json_error( array( 'message' => __( 'Enter the API login and password.', 'paynet-for-woocommerce' ) ) );
		}
		$api = new Paynet_WC_Api( 'test' === $mode, $username, $password );
		$res = $api->check_auth();
		if ( 200 === $res['code'] && ! empty( $res['data']['access_token'] ) ) {
			wp_send_json_success( array( 'message' => __( 'Connected.', 'paynet-for-woocommerce' ) ) );
		}
		if ( 0 === $res['code'] ) {
			/* translators: %s: error text */
			$message = sprintf( __( 'No answer from Paynet: %s', 'paynet-for-woocommerce' ), $res['error'] );
		} else {
			/* translators: 1: HTTP code, 2: Paynet error code, 3: error text */
			$message = sprintf( __( 'Error %1$d %2$s: %3$s', 'paynet-for-woocommerce' ), $res['code'], $res['error_code'], $res['error'] );
		}
		wp_send_json_error( array( 'message' => $message ) );
	}

	/**
	 * Custom field types are display-only.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return string
	 */
	public function validate_paynet_test_fill_field( $key, $value ) {
		return '';
	}

	/**
	 * Custom field types are display-only.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return string
	 */
	public function validate_paynet_check_field( $key, $value ) {
		return '';
	}

	/**
	 * Custom field types are display-only.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return string
	 */
	public function validate_paynet_callback_field( $key, $value ) {
		return '';
	}

	/**
	 * Custom field types are display-only.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return string
	 */
	public function validate_paynet_salt_field( $key, $value ) {
		return '';
	}

	/**
	 * Save settings; handle "Regenerate" salt.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		check_admin_referer( 'woocommerce-settings' );

		// "Regenerate" sets this flag and clicks the regular Save button (WooCommerce saves only on "save").
		if ( ! empty( $_POST['paynet_wc_regenerate_salt'] ) && current_user_can( 'manage_woocommerce' ) ) {
			update_option( self::SALT_OPTION, Paynet_WC_Order_Number::new_salt(), false );
		}

		$saved = parent::process_admin_options();

		if ( $this->is_test_mode() ) {
			self::get_salt();
		}
		return $saved;
	}

	/**
	 * Settings screen: test-mode banner and the permanent notice (ТЗ разд. 10).
	 */
	public function admin_options() {
		$currency = get_woocommerce_currency();
		if ( null === Paynet_WC_Order_Body::currency_code( $currency ) ) {
			/* translators: %s: store currency */
			echo '<div class="notice notice-error inline paynet-wc-currency-notice"><p>' . esc_html( sprintf( __( 'Paynet accepts MDL, USD and EUR. The store currency is %s, so Paynet is not shown to customers.', 'paynet-for-woocommerce' ), $currency ) ) . '</p></div>';
		} elseif ( $this->is_test_mode() && 'MDL' !== $currency ) {
			echo '<div class="notice notice-warning inline paynet-wc-currency-notice"><p>' . esc_html__( 'Only MDL is available in the Paynet test environment.', 'paynet-for-woocommerce' ) . '</p></div>';
		}
		if ( $this->title_names_one_method() ) {
			echo '<div class="notice notice-warning inline paynet-wc-title-notice"><p>' . esc_html__( 'With several payment methods use a general title, for example "Online payment".', 'paynet-for-woocommerce' ) . '</p></div>';
		}
		if ( ! $this->is_configured() ) {
			$names   = array(
				'username'  => __( 'API login', 'paynet-for-woocommerce' ),
				'password'  => __( 'API password', 'paynet-for-woocommerce' ),
				'sale_area' => __( 'SaleArea', 'paynet-for-woocommerce' ),
			);
			$missing = array();
			foreach ( $names as $field => $label ) {
				if ( '' === $this->credential( $field ) ) {
					$missing[] = $label;
				}
			}
			echo '<div class="notice notice-info inline paynet-wc-config-notice"><p>' . esc_html__( 'Enter the API login, password and SaleArea of the selected mode: until then Paynet is not shown to customers.', 'paynet-for-woocommerce' );
			/* translators: 1: "Live" or "Test", 2: list of empty fields. */
			echo ' ' . esc_html( sprintf( __( 'Not saved (%1$s): %2$s.', 'paynet-for-woocommerce' ), $this->is_test_mode() ? __( 'Test', 'paynet-for-woocommerce' ) : __( 'Live', 'paynet-for-woocommerce' ), implode( ', ', $missing ) ) ) . '</p></div>';
		}
		if ( $this->is_test_mode() ) {
			echo '<div class="notice notice-warning inline paynet-wc-test-notice"><p><strong>' . esc_html__( 'TEST MODE', 'paynet-for-woocommerce' ) . '</strong></p>';
			echo '<p>' . esc_html__( 'The Paynet test account is shared by all developers. Therefore:', 'paynet-for-woocommerce' ) . '</p><ol>';
			echo '<li><strong>' . esc_html__( 'Payment notifications do not reach your site.', 'paynet-for-woocommerce' ) . '</strong> ' . esc_html__( 'Paynet sends notifications to one address per sale area, and the test sale area is shared. The order status is updated when the customer returns to your site after payment and by a background check (after 2, 5, 15 and 30 minutes). In live mode notifications arrive once you send the Callback URL to Paynet for your sale area.', 'paynet-for-woocommerce' ) . '</li>';
			echo '<li><strong>' . esc_html__( 'A payment creation error may be caused by an order number collision', 'paynet-for-woocommerce' ) . '</strong> ' . esc_html__( 'with another user. The plugin adds a random salt to order numbers; if errors repeat, click "Regenerate".', 'paynet-for-woocommerce' ) . '</li>';
			echo '</ol></div>';
		}
		parent::admin_options();
	}

	/**
	 * Admin script for the Copy button.
	 *
	 * @param string $hook Current admin page.
	 */
	public function admin_scripts( $hook ) {
		if ( 'woocommerce_page_wc-settings' !== $hook ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides whether to load the media library.
		if ( isset( $_GET['section'] ) && self::ID === sanitize_key( wp_unslash( $_GET['section'] ) ) ) {
			wp_enqueue_media(); // "Replace icons".
		}
		wp_enqueue_script( 'paynet-wc-admin', PAYNET_WC_URL . 'assets/js/admin.js', array(), PAYNET_WC_VERSION, true );
		wp_localize_script(
			'paynet-wc-admin',
			'paynetWcAdmin',
			array( 'chooseIcon' => __( 'Choose an icon', 'paynet-for-woocommerce' ) )
		);
	}

	/**
	 * Ready to take payments: enabled, credentials filled, currency supported.
	 *
	 * @return bool
	 */
	public function is_ready() {
		return 'yes' === $this->enabled && $this->is_configured() && null !== Paynet_WC_Order_Body::currency_code( get_woocommerce_currency() );
	}

	/**
	 * Available to customers.
	 *
	 * @return bool
	 */
	public function is_available() {
		return $this->is_ready() && parent::is_available();
	}

	/**
	 * Create (or resume) the payment and send the customer to the Paynet page (ТЗ разд. 7.1).
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}
		$order->update_meta_data( Paynet_WC_Payment::META_METHOD, $this->posted_method() );
		$this->cards()->remember_choice( $order ); // Saves the order.
		$result = $this->payments()->pay( $order );
		if ( isset( $result['redirect'] ) ) {
			return array(
				'result'   => 'success',
				'redirect' => $result['redirect'],
			);
		}
		wc_add_notice( isset( $result['error'] ) ? $result['error'] : __( 'Could not proceed to payment, please try again.', 'paynet-for-woocommerce' ), 'error' );
		return array( 'result' => 'failure' );
	}

	/**
	 * Refund through Paynet (ТЗ разд. 9).
	 *
	 * @param int        $order_id Order ID.
	 * @param float|null $amount   Amount.
	 * @param string     $reason   Reason.
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'paynet_refund_order', __( 'Order not found.', 'paynet-for-woocommerce' ) );
		}
		if ( null === $amount ) {
			$amount = $order->get_remaining_refund_amount();
		}
		return ( new Paynet_WC_Refund( $this ) )->refund( $order, $amount, (string) $reason );
	}

	/**
	 * Thank-you page: "payment is being processed" while the order is not paid yet (ТЗ разд. 7.4).
	 *
	 * @param int $order_id Order ID.
	 */
	public static function thankyou_text( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() || $order->has_status( array( 'failed', 'cancelled', 'on-hold' ) ) ) {
			return;
		}
		echo '<p class="paynet-wc-pending woocommerce-info">' . esc_html__( 'The payment is being processed. The order status will be updated automatically within a few minutes.', 'paynet-for-woocommerce' ) . '</p>';
	}
}
