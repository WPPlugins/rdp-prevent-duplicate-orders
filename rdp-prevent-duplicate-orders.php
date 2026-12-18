<?php
/**
 * Plugin Name:       RDP Prevent Duplicate Orders
 * Plugin URI:        https://rawdogplugins.com/plugins/rdp-prevent-duplicate-orders.html
 * Description:       Detects when a logged-in customer attempts to place an order matching one they already placed within a configurable time window. Warns the customer with the original order details and requires explicit confirmation before allowing a second order through.
 * Version:           1.0.0
 * Requires at least: 5.9
 * Requires PHP:      7.4
 * Author:            Raw Dog Plugins
 * Author URI:        https://rawdogplugins.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rdp-prevent-duplicate-orders
 * WC requires at least: 6.0
 * WC tested up to:   9.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 *
 * All functionality lives here to keep things tidy and avoid polluting
 * the global namespace.
 */
class RDPDO_Prevent_Duplicate_Orders {

        /**
         * Option key used to store the detection window (in minutes).
         */
        const OPTION_KEY = 'rdpdo_detection_minutes';

        const WARNING_KEY  = 'rdpdo_duplicate_warning';
        const APPROVAL_KEY = 'rdpdo_blocks_approval';

        /**
         * POST field name for the "yes, place the order anyway" checkbox.
         */
        const CHECKBOX_FIELD = 'rdpdo_confirm_duplicate';

        /**
         * Singleton instance.
         *
         * @var self|null
         */
        private static $instance = null;

        /**
         * Get or create the singleton instance.
         *
         * @return self
         */
        public static function instance() {
                if ( null === self::$instance ) {
                        self::$instance = new self();
                }
                return self::$instance;
        }

        /**
         * Constructor — registers all WordPress/WooCommerce hooks.
         */
        private function __construct() {
                // Declare HPOS compatibility.
                add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );

                // ── Admin: Settings shortcut link on the Plugins page ─────────────────
                add_filter(
                        'plugin_action_links_' . plugin_basename( __FILE__ ),
                        array( $this, 'add_settings_action_link' )
                );

                // ── Settings ──────────────────────────────────────────────────────────
                add_filter( 'woocommerce_get_settings_advanced', array( $this, 'add_settings' ), 20, 2 );

                // ── Checkout: inject the confirmation checkbox above the Place Order button ──
                add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_assets' ) );
                add_action( 'woocommerce_review_order_before_submit', array( $this, 'render_confirmation_checkbox' ) );

                // ── Checkout: main duplicate-detection validation ──────────────────────
                add_action( 'woocommerce_checkout_process', array( $this, 'check_for_duplicate_order' ) );

                // ── AJAX: resend customer invoice email for the original order ─────────
                add_action( 'wp_ajax_rdpdo_resend_email', array( $this, 'ajax_resend_email' ) );

                // ── Blocks / Store API checkout: duplicate-detection validation ─────────
                // woocommerce_checkout_process does not fire for Blocks checkout.
                // The Store API uses this action instead. Both hooks coexist safely —
                // only one will fire depending on which checkout type the store uses.
                add_action(
                        'woocommerce_store_api_checkout_update_order_from_request',
                        array( $this, 'check_for_duplicate_order_blocks' ),
                        10,
                        2
                );

                // ── Blocks / Store API checkout: URL-based bypass handler ──────────────
                // When the customer clicks the "confirm here" link in the Blocks error
                // message, this sets the session bypass flag and redirects cleanly.
                add_action( 'wp', array( $this, 'maybe_set_blocks_bypass_from_url' ) );
        }

        // ══════════════════════════════════════════════════════════════════════════
        // Admin: Plugins page action link
        // ══════════════════════════════════════════════════════════════════════════

        /**
         * Prepend a "Settings" link to the plugin's action links on the Plugins page.
         *
         * This puts a direct shortcut to WooCommerce → Settings → Advanced right next
         * to the Deactivate link so store owners can jump to the settings immediately
         * after activation without hunting through the WooCommerce menus.
         *
         * @param array $links Existing plugin action links.
         * @return array Modified links with Settings prepended.
         */
        public function add_settings_action_link( $links ) {
                $settings_url  = admin_url( 'admin.php?page=wc-settings&tab=advanced' );
                $settings_link = sprintf(
                        '<a href="%s">%s</a>',
                        esc_url( $settings_url ),
                        esc_html__( 'Settings', 'rdp-prevent-duplicate-orders' )
                );
                array_unshift( $links, $settings_link );
                return $links;
        }

        // ══════════════════════════════════════════════════════════════════════════
        // HPOS (High-Performance Order Storage) compatibility declaration
        // ══════════════════════════════════════════════════════════════════════════

        /**
         * Tell WooCommerce this plugin is compatible with HPOS / Custom Order Tables.
         */
        public function declare_hpos_compatibility() {
                if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
                        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                                'custom_order_tables',
                                __FILE__,
                                true
                        );
                }
        }

        // ══════════════════════════════════════════════════════════════════════════
        // Settings
        // ══════════════════════════════════════════════════════════════════════════

        /**
         * Add a numeric field to WooCommerce → Settings → Advanced so the store
         * owner can configure how many minutes back we look for duplicates.
         *
         * @param array  $settings Existing settings array.
         * @param string $current_section Current settings section.
         * @return array Modified settings array.
         */
        public function add_settings( $settings, $current_section ) {
                if ( '' !== $current_section ) {
                        return $settings;
                }

                $new_settings = array(
                        array(
                                'title' => __( 'RDP Prevent Duplicate Orders', 'rdp-prevent-duplicate-orders' ),
                                'type'  => 'title',
                                'desc'  => __( 'Warn customers when they attempt to place an order that matches one they recently placed. Only applies to logged-in customers.', 'rdp-prevent-duplicate-orders' ),
                                'id'    => 'rdpdo_section_title',
                        ),
                        array(
                                'title'             => __( 'Detection window (minutes)', 'rdp-prevent-duplicate-orders' ),
                                'desc'              => __( 'How many minutes back to look for matching orders. Default is 12 minutes. Minimum 5, maximum 60.', 'rdp-prevent-duplicate-orders' ),
                                'id'                => self::OPTION_KEY,
                                'default'           => $this->get_detection_minutes(),
                                'type'              => 'number',
                                'css'               => 'width: 80px;',
                                'custom_attributes' => array(
                                        'min'  => 5,
                                        'max'  => 60,
                                        'step' => 1,
                                ),
                                'autoload'          => false,
                        ),
                        array(
                                'title'             => __( 'Product overlap threshold (%)', 'rdp-prevent-duplicate-orders' ),
                                'desc'              => __( 'The percentage of distinct products and variations that must match in both baskets. Quantities are ignored. Default is 80. Minimum 50, maximum 100.', 'rdp-prevent-duplicate-orders' ),
                                'id'                => 'rdpdo_overlap_threshold',
                                'default'           => $this->get_overlap_threshold(),
                                'type'              => 'number',
                                'css'               => 'width: 60px;',
                                'custom_attributes' => array(
                                        'min'  => 50,
                                        'max'  => 100,
                                        'step' => 1,
                                ),
                                'autoload'          => false,
                        ),
                        array(
                                'type' => 'sectionend',
                                'id'   => 'rdpdo_section_end',
                        ),
                );

                // Append the complete section after WooCommerce closes its own settings sections.
                return array_merge( $settings, $new_settings );
        }

        /**
         * Retrieve the configured detection window in minutes, falling back to 12.
         *
         * @return int Minutes.
         */
        private function get_detection_minutes() {
                $saved = get_option( self::OPTION_KEY, false );
                $minutes = (int) ( false === $saved ? get_option( 'wc_dog_detection_minutes', 12 ) : $saved );
                // Clamp to a safe range so edge-case DB values don't cause problems.
                return max( 5, min( 60, $minutes ) );
        }

        /**
         * Retrieve the configured product overlap threshold (%), falling back to 80.
         *
         * @return int Percentage (50–100).
         */
        private function get_overlap_threshold() {
                $saved = get_option( 'rdpdo_overlap_threshold', false );
                $threshold = (int) ( false === $saved ? get_option( 'wc_dog_overlap_threshold', 80 ) : $saved );
                return max( 50, min( 100, $threshold ) );
        }

        // ══════════════════════════════════════════════════════════════════════════
        // AJAX: resend customer invoice email
        // ══════════════════════════════════════════════════════════════════════════

        /**
         * AJAX handler for the "Resend confirmation email" button in the duplicate notice.
         *
         * Security checks performed in order:
         *  1. Nonce verification — rejects tampered/replayed requests.
         *  2. Order existence — rejects invalid or deleted order IDs.
         *  3. Ownership check — rejects requests where the logged-in user does not
         *     own the target order (prevents one customer resending emails for
         *     another customer's order).
         *
         * On success, triggers WooCommerce's built-in "Customer Invoice / Order Details"
         * email for the specified order and returns JSON { success: true }.
         * On failure, returns JSON { success: false, data: '<message>' } with an
         * appropriate HTTP status code.
         *
         * Registered for logged-in users only (wp_ajax_ prefix, no wp_ajax_nopriv_
         * variant) since the plugin only applies to registered customers.
         */
        public function ajax_resend_email() {
                // ── 1. Nonce check ────────────────────────────────────────────────────
                if ( ! check_ajax_referer( 'rdpdo_resend_nonce', 'nonce', false ) ) {
                        wp_send_json_error( __( 'Security check failed. Please refresh the page and try again.', 'rdp-prevent-duplicate-orders' ), 403 );
                }

                // ── 2. Validate and load the order ────────────────────────────────────
                $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
                if ( ! $order_id ) {
                        wp_send_json_error( __( 'Invalid order.', 'rdp-prevent-duplicate-orders' ), 400 );
                }

                $order = wc_get_order( $order_id );
                if ( ! $order ) {
                        wp_send_json_error( __( 'Order not found.', 'rdp-prevent-duplicate-orders' ), 404 );
                }

                // ── 3. Ownership check ────────────────────────────────────────────────
                if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
                        wp_send_json_error( __( 'You do not have permission to do this.', 'rdp-prevent-duplicate-orders' ), 403 );
                }

                // ── 4. Send the customer invoice email ────────────────────────────────
                // WC_Email_Customer_Invoice is the "Customer Invoice / Order Details"
                // email — it works regardless of order status and gives the customer a
                // full summary of their order including items, totals, and billing info.
                $mailer = WC()->mailer();
                $emails = $mailer->get_emails();

                if ( isset( $emails['WC_Email_Customer_Invoice'] ) ) {
                        $emails['WC_Email_Customer_Invoice']->trigger( $order_id );
                        wp_send_json_success( __( 'Email sent.', 'rdp-prevent-duplicate-orders' ) );
                } else {
                        wp_send_json_error( __( 'Could not send the email. Please try again or contact support.', 'rdp-prevent-duplicate-orders' ), 500 );
                }
        }

        // ══════════════════════════════════════════════════════════════════════════
        // Checkout: render the confirmation checkbox
        // ══════════════════════════════════════════════════════════════════════════

        public function enqueue_checkout_assets() {
                if ( ! is_checkout() || is_wc_endpoint_url() || ! is_user_logged_in() ) {
                        return;
                }

                wp_enqueue_style( 'rdpdo-checkout', plugins_url( 'assets/checkout.css', __FILE__ ), array(), '1.0.0' );
                wp_enqueue_script( 'rdpdo-checkout', plugins_url( 'assets/checkout.js', __FILE__ ), array( 'jquery' ), '1.0.0', true );
                wp_localize_script( 'rdpdo-checkout', 'rdpdoCheckout', array(
                        'sending' => __( 'Sending…', 'rdp-prevent-duplicate-orders' ),
                        'sent'    => __( '✓ Email sent', 'rdp-prevent-duplicate-orders' ),
                        'inbox'   => __( 'Check your inbox — it should arrive within a few minutes.', 'rdp-prevent-duplicate-orders' ),
                        'error'   => __( 'Something went wrong — please try again.', 'rdp-prevent-duplicate-orders' ),
                        'network' => __( 'Network error — please check your connection and try again.', 'rdp-prevent-duplicate-orders' ),
                ) );
        }

        /**
         * Render the Classic Checkout confirmation control in the order review fragment.
         */
        public function render_confirmation_checkbox() {
                // Only relevant on the checkout page for logged-in users.
                if ( ! is_checkout() || ! is_user_logged_in() ) {
                        return;
                }

                $warning = WC()->session ? WC()->session->get( self::WARNING_KEY, array() ) : array();
                $show_confirmation = WC()->cart && 'classic' === ( $warning['mode'] ?? '' )
                        && ( $warning['cart_hash'] ?? '' ) === WC()->cart->get_cart_hash();
                ?>
                <div id="rdpdo-confirm-wrapper"<?php if ( ! $show_confirmation ) : ?> hidden<?php endif; ?>>
                        <p class="rdpdo-confirmation-title">
                                <?php esc_html_e( 'It looks like you already placed this order.', 'rdp-prevent-duplicate-orders' ); ?>
                        </p>
                        <p class="rdpdo-confirmation-copy">
                                <?php esc_html_e( 'Please scroll up to review the details of your existing order before continuing. If you genuinely need a second, separate order, tick the box below.', 'rdp-prevent-duplicate-orders' ); ?>
                        </p>
                        <label for="<?php echo esc_attr( self::CHECKBOX_FIELD ); ?>" class="rdpdo-confirmation-label">
                                <input
                                        type="checkbox"
                                        id="<?php echo esc_attr( self::CHECKBOX_FIELD ); ?>"
                                        name="<?php echo esc_attr( self::CHECKBOX_FIELD ); ?>"
                                        value="1"
                                        class="rdpdo-confirmation-input"
                                />
                                <span><?php esc_html_e( 'Yes, I understand — I want to place an additional separate order', 'rdp-prevent-duplicate-orders' ); ?></span>
                        </label>
                </div>
                <?php
        }

        // ══════════════════════════════════════════════════════════════════════════
        // Checkout: duplicate detection
        // ══════════════════════════════════════════════════════════════════════════

        /**
         * Keep overlapping checkout submissions for this account from validating
         * at the same time. Hold the lock through order creation and payment.
         */
        private function lock_checkout( $user_id ) {
                global $wpdb;

                $lock_name = 'rdpdo_' . sha1( DB_NAME . ':' . $wpdb->prefix . ':' . $user_id );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquiring a connection-scoped lock requires a live query.
                $acquired  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );

                if ( '1' !== (string) $acquired ) {
                        return '0' === (string) $acquired
                                ? __( 'Another checkout attempt is still processing. Please check your orders before trying again.', 'rdp-prevent-duplicate-orders' )
                                : __( 'We could not verify whether another checkout is running. Please try again shortly.', 'rdp-prevent-duplicate-orders' );
                }

                register_shutdown_function( static function () use ( $wpdb, $lock_name ) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the lock on the current database connection.
                        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
                } );

                return '';
        }

        public function check_for_duplicate_order() {
                if ( ! is_user_logged_in() || ! WC()->cart || WC()->cart->is_empty() ) {
                        return;
                }

                $user_id    = get_current_user_id();
                $lock_error = $this->lock_checkout( $user_id );
                if ( '' !== $lock_error ) {
                        wc_add_notice( $lock_error, 'error' );
                        return;
                }

                $duplicate = $this->find_duplicate_order( $user_id );
                // WooCommerce verifies its checkout nonce before invoking this hook.
                // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $confirmed = isset( $_POST[ self::CHECKBOX_FIELD ] ) && '1' === $_POST[ self::CHECKBOX_FIELD ];

                if ( $this->needs_confirmation( $duplicate, 'classic', $confirmed ) ) {
                        if ( WC()->session ) {
                                WC()->session->set( 'refresh_totals', true );
                        }
                        wc_add_notice( $this->build_notice_html( $duplicate ), 'error' );
                }
        }

        public function check_for_duplicate_order_blocks( $order, $request ) {
                if ( 'POST' !== $request->get_method() || ! is_user_logged_in() || ! WC()->cart || WC()->cart->is_empty() ) {
                        return;
                }

                $user_id    = get_current_user_id();
                $lock_error = $this->lock_checkout( $user_id );
                if ( '' !== $lock_error ) {
                        $this->throw_blocks_error( 'rdpdo_checkout_busy', $lock_error, 409 );
                }

                $duplicate = $this->find_duplicate_order( $user_id );
                if ( $this->needs_confirmation( $duplicate, 'blocks' ) ) {
                        $warning = WC()->session ? WC()->session->get( self::WARNING_KEY, array() ) : array();
                        $message = $this->build_blocks_error_message( $duplicate, $warning['token'] ?? '' );
                        $this->throw_blocks_error( 'rdpdo_duplicate_order', $message, 400 );
                }
        }

        private function throw_blocks_error( $code, $message, $status ) {
                $allowed_html = array( 'a' => array( 'href' => array() ) );

                if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
                        throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( esc_html( $code ), wp_kses( $message, $allowed_html ), (int) $status );
                }

                throw new \Exception( wp_kses( $message, $allowed_html ) );
        }

        /**
         * Track the displayed warning separately from explicit Blocks approval.
         * Bind both checkout flows to the current cart, original order and mode.
         */
        private function needs_confirmation( $duplicate, $mode, $classic_confirmed = false ) {
                $session = WC()->session;
                if ( ! $session ) {
                        return null !== $duplicate;
                }

                $warning  = $session->get( self::WARNING_KEY, array() );
                $approval = $session->get( self::APPROVAL_KEY, '' );
                $session->__unset( self::APPROVAL_KEY );

                if ( null === $duplicate ) {
                        $session->__unset( self::WARNING_KEY );
                        return false;
                }

                $order_id  = $duplicate->get_id();
                $cart_hash = WC()->cart->get_cart_hash();
                $matches   = ( $warning['mode'] ?? '' ) === $mode
                        && ( $warning['order_id'] ?? 0 ) === $order_id
                        && ( $warning['cart_hash'] ?? '' ) === $cart_hash;

                $confirmed = 'classic' === $mode ? $classic_confirmed
                        : '' !== $approval && $approval === ( $warning['token'] ?? '' );

                if ( $matches && $confirmed ) {
                        $session->__unset( self::WARNING_KEY );
                        return false;
                }

                if ( ! $matches ) {
                        $session->set( self::WARNING_KEY, array(
                                'mode'      => $mode,
                                'order_id'  => $order_id,
                                'cart_hash' => $cart_hash,
                                'token'     => wp_generate_uuid4(),
                        ) );
                }

                return true;
        }

        /**
         * Build the error message string for the Blocks checkout error area.
         *
         * Unlike the classic checkout notice (which can render full HTML inside a
         * WooCommerce notice wrapper), the Blocks checkout error area renders plain
         * text or very limited markup. This method produces a clear, readable message
         * with order details and a nonce-protected link the customer can click to
         * confirm they want a second order.
         *
         * @param WC_Order $order The duplicate order.
         * @return string Error message string.
         */
        private function build_blocks_error_message( WC_Order $order, $token ) {
                $order_id      = $order->get_id();
                $order_number  = $order->get_order_number();
                $order_total   = wp_strip_all_tags( $order->get_formatted_order_total() );
                $order_date    = $order->get_date_created();
                $minutes       = $this->get_detection_minutes();
                $matched_count = $this->get_matched_product_count( $order );

                // Relative "X minutes ago" string.
                $time_ago = '';
                if ( $order_date instanceof WC_DateTime ) {
                        $seconds_ago = time() - $order_date->getTimestamp();
                        if ( $seconds_ago < 60 ) {
                                $time_ago = __( 'less than a minute ago', 'rdp-prevent-duplicate-orders' );
                        } else {
                                $mins_ago = (int) round( $seconds_ago / 60 );
                                $time_ago = sprintf(
                                        /* translators: %d = number of minutes */
                                        _n( '%d minute ago', '%d minutes ago', $mins_ago, 'rdp-prevent-duplicate-orders' ),
                                        $mins_ago
                                );
                        }
                }

                // Item summary (up to 5).
                $item_lines = array();
                $line_items = $order->get_items( 'line_item' );
                $item_count = count( $line_items );
                $shown      = 0;
                foreach ( $line_items as $item ) {
                        if ( $shown >= 5 ) {
                                break;
                        }
                        $item_lines[] = $item->get_name() . ' x' . $item->get_quantity();
                        $shown++;
                }
                $item_summary = implode( ', ', $item_lines );
                if ( $item_count > 5 ) {
                        $item_summary .= ', ' . sprintf(
                                /* translators: %d = number of additional items */
                                __( 'and %d more', 'rdp-prevent-duplicate-orders' ),
                                $item_count - 5
                        );
                }

                // Nonce-protected confirmation URL.
                // Clicking this link sets the session bypass flag via maybe_set_blocks_bypass_from_url()
                // and redirects to the clean checkout URL so the customer can resubmit.
                $confirm_url = add_query_arg(
                        array(
                                'rdpdo_confirm' => $order_id,
                                '_wpnonce'       => wp_create_nonce( 'rdpdo_confirm_' . $order_id . '_' . $token ),
                        ),
                        wc_get_checkout_url()
                );

                $message  = sprintf(
                        /* translators: 1: order number, 2: "X minutes ago", 3: matched product count */
                        __( 'Wait — you may have already placed this order. Order #%1$s was placed %2$s. %3$s of the same product(s) appear in your current cart.', 'rdp-prevent-duplicate-orders' ),
                        $order_number,
                        $time_ago,
                        $matched_count
                );
                if ( $item_summary ) {
                        $message .= ' ' . sprintf(
                                /* translators: %s = item list */
                                __( 'Items: %s.', 'rdp-prevent-duplicate-orders' ),
                                $item_summary
                        );
                }
                $message .= ' ' . sprintf(
                        /* translators: %s = formatted total */
                        __( 'Total: %s.', 'rdp-prevent-duplicate-orders' ),
                        $order_total
                );
                $message .= ' ' . __( 'Please check your inbox for a confirmation email before continuing.', 'rdp-prevent-duplicate-orders' );
                if ( '' === $token ) {
                        return $message;
                }

                $message .= ' ' . sprintf(
                        /* translators: %s = HTML anchor tag linking to the confirmation URL */
                        __( 'If you genuinely need a separate additional order, %s.', 'rdp-prevent-duplicate-orders' ),
                        '<a href="' . esc_url( $confirm_url ) . '">'
                        . esc_html__( 'click here to confirm and resubmit', 'rdp-prevent-duplicate-orders' )
                        . '</a>'
                );

                return $message;
        }

        /**
         * Handle the URL-based bypass confirmation for Blocks checkout.
         *
         * When a duplicate is detected in Blocks checkout, the error message includes
         * a nonce-protected URL (?rdpdo_confirm=<order_id>&_wpnonce=<nonce>). When
         * the customer clicks that link, this method fires on the `wp` action, validates
         * the nonce, cart, and ownership, records approval, then redirects to the
         * clean checkout URL. On the customer's next Place Order attempt the bypass
         * session is read by check_for_duplicate_order_blocks() and the order proceeds.
         *
         * Runs on every page load but exits immediately unless the query param is present
         * and the page is the checkout. Zero overhead for normal page loads.
         */
        public function maybe_set_blocks_bypass_from_url() {
                // Only act on the checkout page for logged-in users.
                if ( ! is_checkout() || ! is_user_logged_in() ) {
                        return;
                }

                // Only act when our query param is present.
                if ( empty( $_GET['rdpdo_confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                        return;
                }

                $order_id = absint( $_GET['rdpdo_confirm'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                if ( ! $order_id ) {
                        return;
                }

                if ( ! WC()->session || ! WC()->cart ) {
                        return;
                }

                $warning = WC()->session->get( self::WARNING_KEY, array() );
                $token   = $warning['token'] ?? '';
                if (
                        'blocks' !== ( $warning['mode'] ?? '' )
                        || $order_id !== ( $warning['order_id'] ?? 0 )
                        || WC()->cart->get_cart_hash() !== ( $warning['cart_hash'] ?? '' )
                        || '' === $token
                        || ! isset( $_GET['_wpnonce'] )
                        || ! is_string( $_GET['_wpnonce'] )
                        || ! wp_verify_nonce( sanitize_key( $_GET['_wpnonce'] ), 'rdpdo_confirm_' . $order_id . '_' . $token )
                ) {
                        return;
                }

                $order = wc_get_order( $order_id );
                if ( ! $order || (int) $order->get_customer_id() !== get_current_user_id() ) {
                        return;
                }

                WC()->session->set( self::APPROVAL_KEY, $token );

                // Redirect to clean checkout URL (removes the query params).
                wp_safe_redirect( wc_get_checkout_url() );
                exit;
        }

        /**
         * Query WooCommerce for recent orders from the given user that contain the
         * same set of products as the current cart.
         *
         * @param int $user_id WordPress user ID.
         * @return WC_Order|null The first matching duplicate order, or null if none found.
         */
        private function find_duplicate_order( $user_id ) {
                $minutes     = $this->get_detection_minutes();
                $cutoff_unix = time() - ( $minutes * 60 );

                // Include immediately completed orders. Cancelled and failed orders
                // remain eligible for a fresh checkout attempt.
                $statuses = array( 'wc-pending', 'wc-on-hold', 'wc-processing', 'wc-completed' );

                // Fetch recent orders for this user.  We intentionally avoid relying
                // solely on a date filter passed to wc_get_orders() because the
                // `date_created` operator support varies between classic storage and
                // HPOS, and across WC versions.  Instead, we fetch the N most recent
                // orders and apply the precise date cutoff ourselves in PHP below.
                //
                // The query limit defaults to 25 and is filterable via
                // `rdpdo_order_query_limit` for stores with high-frequency ordering.
                $legacy_limit = apply_filters( 'wc_dog_order_query_limit', 25 );
                $query_limit = (int) apply_filters( 'rdpdo_order_query_limit', $legacy_limit );
                $query_limit = max( 1, $query_limit ); // Ensure a sane minimum.

                $args = array(
                        'customer_id' => $user_id,
                        'status'      => $statuses,
                        'limit'       => $query_limit,
                        'orderby'     => 'date',
                        'order'       => 'DESC',
                        'return'      => 'objects',
                );

                $orders = wc_get_orders( $args );

                if ( empty( $orders ) ) {
                        return null;
                }

                // Build a product set for the current cart once, outside the loop.
                // The set maps 'product_id:variation_id' => true (quantity ignored).
                $cart_product_set = $this->get_cart_product_set();

                if ( empty( $cart_product_set ) ) {
                        return null;
                }

                $threshold = $this->get_overlap_threshold();

                foreach ( $orders as $order ) {
                        // ── Enforce the time window in PHP ────────────────────────────────
                        // This is the authoritative date check. wc_get_orders() returns orders
                        // sorted newest-first, so once we pass the cutoff we can stop early.
                        $order_date = $order->get_date_created();
                        if ( ! $order_date instanceof WC_DateTime ) {
                                continue;
                        }
                        if ( $order_date->getTimestamp() < $cutoff_unix ) {
                                // All subsequent orders are older — no need to continue.
                                break;
                        }

                        // ── Percentage-based product overlap check ────────────────────────
                        // Require the configured share of both baskets to match.
                        // If the overlap meets or exceeds the threshold, treat as duplicate.
                        $order_product_set = $this->get_order_product_set( $order );
                        $overlap           = $this->calculate_overlap_percentage( $cart_product_set, $order_product_set );

                        if ( $overlap >= $threshold ) {
                                return $order;
                        }
                }

                return null;
        }

        /**
         * Build a product set from the current WooCommerce cart.
         *
         * Returns an associative array keyed by 'product_id:variation_id' mapped to
         * boolean true. Quantities are intentionally excluded — only which products
         * are present matters for overlap detection.
         *
         * @return array<string, true> Product key => true map, empty if cart is empty.
         */
        private function get_cart_product_set() {
                if ( ! WC()->cart || WC()->cart->is_empty() ) {
                        return array();
                }

                $set = array();
                foreach ( WC()->cart->get_cart() as $cart_item ) {
                        $key       = (int) $cart_item['product_id'] . ':' . (int) $cart_item['variation_id'];
                        $set[ $key ] = true;
                }

                return $set;
        }

        /**
         * Build a product set from an existing WC_Order.
         *
         * Uses the same key format as {@see get_cart_product_set()} so the two sets
         * can be compared directly.
         *
         * @param WC_Order $order The order to extract products from.
         * @return array<string, true> Product key => true map, empty if order has no items.
         */
        private function get_order_product_set( WC_Order $order ) {
                $line_items = $order->get_items( 'line_item' );
                if ( empty( $line_items ) ) {
                        return array();
                }

                $set = array();
                foreach ( $line_items as $item ) {
                        /** @var WC_Order_Item_Product $item */
                        $key       = (int) $item->get_product_id() . ':' . (int) $item->get_variation_id();
                        $set[ $key ] = true;
                }

                return $set;
        }

        /**
         * Calculate the percentage of order products that appear in the cart.
         *
         * Counts how many of the order's product keys are present in the cart product
         * set, then divides by the size of the larger basket. This requires the
         * configured share of distinct items to match in both baskets.
         *
         * @param array<string, true> $cart_set  Product set from the current cart.
         * @param array<string, true> $order_set Product set from an existing order.
         * @return float Overlap percentage (0–100).
         */
        private function calculate_overlap_percentage( array $cart_set, array $order_set ) {
                $total = max( count( $cart_set ), count( $order_set ) );
                if ( 0 === $total ) {
                        return 0.0;
                }

                $matched = count( array_intersect_key( $order_set, $cart_set ) );
                return ( $matched / $total ) * 100.0;
        }

        /**
         * Return the matched product count for a given order against the current cart.
         *
         * Used by notice builders to tell the customer how many of the order's
         * products appear in their current cart.
         *
         * @param WC_Order $order The order to compare against the current cart.
         * @return int Number of matching products.
         */
        private function get_matched_product_count( WC_Order $order ) {
                $cart_set  = $this->get_cart_product_set();
                $order_set = $this->get_order_product_set( $order );
                return count( array_intersect_key( $order_set, $cart_set ) );
        }

        /**
         * Build the HTML string for the duplicate-order warning notice.
         *
         * The notice is marked with class `rdpdo-duplicate-notice` so the small
         * inline JavaScript can detect it and reveal the confirmation checkbox.
         *
         * @param WC_Order $order The duplicate order to reference.
         * @return string HTML notice content (WooCommerce will escape the wrapper).
         */
        private function build_notice_html( WC_Order $order ) {
                $order_id      = $order->get_id();
                $order_number  = $order->get_order_number();
                $order_total   = $order->get_formatted_order_total();
                $order_date    = $order->get_date_created();
                $order_url     = $order->get_view_order_url();
                $minutes       = $this->get_detection_minutes();
                $matched_count = $this->get_matched_product_count( $order );

                // Human-readable "X minutes ago" timestamp.
                $time_ago = '';
                if ( $order_date instanceof WC_DateTime ) {
                        $seconds_ago = time() - $order_date->getTimestamp();
                        if ( $seconds_ago < 60 ) {
                                $time_ago = __( 'less than a minute ago', 'rdp-prevent-duplicate-orders' );
                        } else {
                                $mins_ago = (int) round( $seconds_ago / 60 );
                                /* translators: %d = number of minutes */
                                $time_ago = sprintf( _n( '%d minute ago', '%d minutes ago', $mins_ago, 'rdp-prevent-duplicate-orders' ), $mins_ago );
                        }
                }

                // Formatted date/time string in the site's local time.
                $formatted_date = $order_date
                        ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $order_date->getTimestamp() )
                        : '';

                // Build an item summary (up to 5 line items, then "and X more").
                $item_lines    = array();
                $line_items    = $order->get_items( 'line_item' );
                $item_count    = count( $line_items );
                $shown         = 0;
                foreach ( $line_items as $item ) {
                        /** @var WC_Order_Item_Product $item */
                        if ( $shown >= 5 ) {
                                break;
                        }
                        $item_lines[] = esc_html( $item->get_name() ) . ' &times; ' . esc_html( $item->get_quantity() );
                        $shown++;
                }
                $item_summary = implode( ', ', $item_lines );
                if ( $item_count > 5 ) {
                        /* translators: %d = number of additional items not listed */
                        $item_summary .= ', ' . sprintf( __( 'and %d more', 'rdp-prevent-duplicate-orders' ), $item_count - 5 );
                }

                ob_start();
                ?>
                <div class="rdpdo-duplicate-notice">
                        <strong><?php esc_html_e( 'Wait — it looks like you may have already placed this order.', 'rdp-prevent-duplicate-orders' ); ?></strong>
                        <p class="rdpdo-details-title">
                                <?php
                                printf(
                                        wp_kses(
                                                /* translators: 1: order view URL, 2: order number, 3: "X minutes ago", 4: matched product count */
                                                __( 'You placed <a href="%1$s"><strong>Order #%2$s</strong></a> %3$s, containing %4$s of the same product(s).', 'rdp-prevent-duplicate-orders' ),
                                                array(
                                                        'a'      => array( 'href' => array() ),
                                                        'strong' => array(),
                                                )
                                        ),
                                        esc_url( $order_url ),
                                        esc_html( $order_number ),
                                        esc_html( $time_ago ),
                                        esc_html( $matched_count )
                                );
                                ?>
                        </p>
                        <?php if ( $item_summary ) : ?>
                        <p class="rdpdo-details">
                                <?php
                                printf(
                                        /* translators: %s = comma-separated list of product names × quantities */
                                        esc_html__( 'Items: %s', 'rdp-prevent-duplicate-orders' ),
                                        wp_kses_post( $item_summary )
                                );
                                ?>
                        </p>
                        <?php endif; ?>
                        <p class="rdpdo-details">
                                <?php
                                printf(
                                        /* translators: %s = formatted order total */
                                        esc_html__( 'Order total: %s', 'rdp-prevent-duplicate-orders' ),
                                        wp_kses_post( $order_total )
                                );
                                if ( $formatted_date ) {
                                        echo ' &mdash; ' . esc_html(
                                                sprintf(
                                                        /* translators: %s = formatted date/time string */
                                                        __( 'Placed at: %s', 'rdp-prevent-duplicate-orders' ),
                                                        $formatted_date
                                                )
                                        );
                                }
                                ?>
                        </p>
                        <p class="rdpdo-email-note">
                                <?php esc_html_e( 'A confirmation email was sent to you. Please check your inbox before placing another order.', 'rdp-prevent-duplicate-orders' ); ?>
                        </p>
                        <p class="rdpdo-instructions">
                                <?php
                                printf(
                                        /* translators: %d = configured detection window in minutes */
                                        esc_html__( 'If you genuinely need a second, separate order, tick the confirmation box below and click Place Order again. This check applies to orders placed within the last %d minutes.', 'rdp-prevent-duplicate-orders' ),
                                        (int) $minutes
                                );
                                ?>
                        </p>
                        <div class="rdpdo-resend">
                                <p class="rdpdo-resend-copy">
                                        <?php esc_html_e( "Didn't receive the email? Send it again:", 'rdp-prevent-duplicate-orders' ); ?>
                                </p>
                                <button
                                        type="button"
                                        id="rdpdo-resend-btn"
                                        data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                        data-nonce="<?php echo esc_attr( wp_create_nonce( 'rdpdo_resend_nonce' ) ); ?>"
                                        data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
                                >
                                        <?php esc_html_e( 'Resend confirmation email', 'rdp-prevent-duplicate-orders' ); ?>
                                </button>
                                <p id="rdpdo-resend-msg" role="status"></p>
                        </div>
                </div>
                <?php
                return ob_get_clean();
        }
}

// ══════════════════════════════════════════════════════════════════════════════
// Bootstrap
// ══════════════════════════════════════════════════════════════════════════════

/**
 * Initialise the plugin after WooCommerce is fully loaded.
 *
 * Using `woocommerce_loaded` (rather than `plugins_loaded`) ensures that all
 * WooCommerce functions and classes are available before we hook into them.
 */
function rdpdo_init() {
        if ( ! class_exists( 'WooCommerce' ) ) {
                return;
        }
        RDPDO_Prevent_Duplicate_Orders::instance();
}
add_action( 'woocommerce_loaded', 'rdpdo_init' );
