<?php
/**
 * WordPress admin surface for the Sorank pairing flow.
 *
 * Renders a single page under the top-level "Sorank" menu with three states :
 * not connected (Connect button), pairing in progress (browser comes back with
 * ?pairing_code=…), connected (Disconnect button).
 *
 * All write actions are CSRF-protected with wp_nonce_field / check_admin_referer
 * and require the manage_options capability.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Admin_Page
{
    public const PAGE_SLUG = 'sorank';
    public const NONCE_CONNECT = 'sorank_connect';
    public const NONCE_DISCONNECT = 'sorank_disconnect';
    public const NONCE_SETTINGS = 'sorank_settings';
    public const OPTION_THEME_BUILDER_COMPAT = Sorank_Elementor_Data::OPTION_THEME_BUILDER_COMPAT;

    private Sorank_Token_Store $token_store;

    private Sorank_Pairing $pairing;

    private Sorank_Elementor_Data $elementor_data;

    /** @var string|null Flash message rendered once at the top of the page. */
    private ?string $notice_message = null;

    private string $notice_kind = 'success';

    public function __construct(Sorank_Token_Store $token_store, Sorank_Pairing $pairing, ?Sorank_Elementor_Data $elementor_data = null)
    {
        $this->token_store = $token_store;
        $this->pairing = $pairing;
        $this->elementor_data = $elementor_data ?? new Sorank_Elementor_Data();
    }

    public function register_hooks(): void
    {
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_init', [$this, 'handle_actions']);
        add_action('admin_init', [$this, 'handle_pairing_callback']);
        add_action('admin_init', [$this, 'record_legacy_pairing_user']);
    }

    public function register_menu(): void
    {
        $icon = defined('SORANK_URL')
            ? SORANK_URL . 'assets/menu-icon.png'
            : 'dashicons-admin-site-alt3';

        add_menu_page(
            'Sorank',
            'Sorank',
            'manage_options',
            self::PAGE_SLUG,
            [$this, 'render'],
            $icon,
            81
        );
    }

    public function handle_actions(): void
    {
        if (!is_admin() || !current_user_can('manage_options')) {
            return;
        }

        // Connect is a nonce-protected link, not a form: a Content Security
        // Policy form-action directive also applies to the redirect that
        // follows a form submission, so Chrome, Edge and Safari cancel the
        // redirect to Sorank on sites that only allow their own origin
        // (form-action 'self'). A link navigation is not subject to it.
        $page = isset($_GET['page']) ? sanitize_key((string) wp_unslash($_GET['page'])) : '';
        $link_action = isset($_GET['sorank_action']) ? sanitize_key((string) wp_unslash($_GET['sorank_action'])) : '';
        if ($page === self::PAGE_SLUG && $link_action === 'connect') {
            check_admin_referer(self::NONCE_CONNECT);
            $this->start_pairing();
            return;
        }

        $action = isset($_POST['sorank_action']) ? sanitize_key((string) wp_unslash($_POST['sorank_action'])) : '';
        if ($action === '') {
            return;
        }

        if ($action === 'disconnect') {
            check_admin_referer(self::NONCE_DISCONNECT);
            $this->disconnect();
            return;
        }

        if ($action === 'save_settings') {
            check_admin_referer(self::NONCE_SETTINGS);
            $this->save_settings();
        }
    }

    /**
     * Called on every admin_init: detects a return from Sorank with
     * ?pairing_code & ?state on our admin page and performs the exchange.
     */
    public function handle_pairing_callback(): void
    {
        if (!is_admin() || !current_user_can('manage_options')) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- This callback is the return leg of an OAuth-like pairing flow. The pairing_code is cryptographically bound to a server-side state nonce + PKCE code_verifier checked below; a WordPress nonce would add no security here.
        $page = isset($_GET['page']) ? sanitize_key((string) wp_unslash($_GET['page'])) : '';
        if ($page !== self::PAGE_SLUG) {
            return;
        }

        $pairing_code = isset($_GET['pairing_code']) ? sanitize_text_field((string) wp_unslash($_GET['pairing_code'])) : '';
        $state        = isset($_GET['state']) ? sanitize_text_field((string) wp_unslash($_GET['state'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ($pairing_code === '' || $state === '') {
            return;
        }

        $session = $this->pairing->get_session($state);
        if ($session === null) {
            $this->set_notice('error', __('Pairing expired or invalid. Please try again.', 'sorank'));
            return;
        }

        $site_url = get_site_url();
        $result = $this->pairing->exchange($site_url, $pairing_code, $state, $session['code_verifier']);
        $this->pairing->clear_session($state);

        if (is_wp_error($result)) {
            /** @var \WP_Error $result */
            $this->set_notice('error', sprintf(
                /* translators: %s is the error message. */
                __('Pairing failed: %s', 'sorank'),
                $result->get_error_message()
            ));
            return;
        }

        $saved = $this->token_store->save($result['token'], $result['email'], $site_url);
        if (!$saved) {
            $this->set_notice(
                'error',
                __('Could not encrypt the Sorank token. Make sure AUTH_KEY is defined in wp-config.php.', 'sorank')
            );
            return;
        }
        // Sorank writes run with the capabilities of the administrator who paired the site.
        $this->token_store->save_paired_user_id(get_current_user_id());

        $this->set_notice('success', __('Sorank is connected.', 'sorank'));

        // Strip query params so a refresh does not retry the exchange.
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE_SLUG . '&sorank_connected=1'));
        exit;
    }

    /**
     * Sites paired before 2.3.0 have no stored pairing user, so Sorank writes
     * keep WordPress's HTML filter and only preserve the stored body on
     * metadata and status changes. On a single site, the first administrator
     * who opens the WordPress admin while the site is connected is recorded
     * as the pairing user, provided WordPress already lets them save
     * unfiltered HTML (manage_options to pair and disconnect, unfiltered_html
     * so the recording grants no trust their own edits do not have).
     *
     * Multisite never records a pairing user passively: the visitor may be a
     * super admin (or be in the network admin) whose unfiltered HTML the
     * subsite's own administrators do not have. Sorank writes there keep the
     * HTML filter and the body preservation until an administrator connects
     * the site again, which records that administrator explicitly.
     */
    public function record_legacy_pairing_user(): void
    {
        if (!is_admin() || is_multisite()) {
            return;
        }
        if (!current_user_can('manage_options') || !current_user_can('unfiltered_html')) {
            return;
        }
        if ($this->token_store->get_paired_user_id() > 0 || !$this->token_store->is_connected()) {
            return;
        }

        $this->token_store->save_paired_user_id(get_current_user_id());
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view this page.', 'sorank'));
        }

        $info = $this->token_store->get_connection_info();
        $connected = $info !== null;
        $notice = $this->notice_message;
        $notice_kind = $this->notice_kind;

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- These query params are read-only flags set by our own wp_safe_redirect() calls after a nonce-protected POST handler. They only drive which translated notice to render, no privileged action.
        if (isset($_GET['sorank_connected']) && $notice === null) {
            $notice      = __('Sorank is connected.', 'sorank');
            $notice_kind = 'success';
        }
        if (isset($_GET['sorank_disconnected']) && $notice === null) {
            $notice      = __('Sorank has been disconnected from this site.', 'sorank');
            $notice_kind = 'success';
        }
        if (isset($_GET['sorank_settings_saved']) && $notice === null) {
            $notice      = __('Settings saved.', 'sorank');
            $notice_kind = 'success';
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $connect_url = wp_nonce_url(
            admin_url('admin.php?page=' . self::PAGE_SLUG . '&sorank_action=connect'),
            self::NONCE_CONNECT
        );
        $disconnect_url = wp_nonce_url(
            admin_url('admin.php?page=' . self::PAGE_SLUG),
            self::NONCE_DISCONNECT
        );
        $settings_url = wp_nonce_url(
            admin_url('admin.php?page=' . self::PAGE_SLUG),
            self::NONCE_SETTINGS
        );
        $theme_builder_compat = (bool) get_option(self::OPTION_THEME_BUILDER_COMPAT, false);
        $single_post_template_detected = $this->elementor_data->has_single_post_template();
        $plugin_version = SORANK_VERSION;

        include SORANK_DIR . 'views/admin-page.php';
    }

    private function start_pairing(): void
    {
        $state = $this->pairing->generate_state();
        $code_verifier = $this->pairing->generate_code_verifier();
        $code_challenge = $this->pairing->build_code_challenge($code_verifier);

        $return_url = admin_url('admin.php?page=' . self::PAGE_SLUG);
        $this->pairing->store_session($state, $code_verifier, $return_url);

        $authorize_url = $this->pairing->build_authorize_url(
            get_site_url(),
            $state,
            $code_challenge,
            $return_url
        );

        // wp_safe_redirect would block the redirect because the host (Sorank) is intentionally external. The URL is built from a constant defined in this plugin file (SORANK_BROWSER_URL / SORANK_API_BASE_URL) plus a known path, not from user input, so it cannot be hijacked into an open redirect.
        wp_redirect($authorize_url); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }

    private function disconnect(): void
    {
        $token = $this->token_store->get_token();
        $site_url = (string) get_site_url();

        if ($token !== null) {
            $this->pairing->notify_disconnect($site_url, $token);
        }

        $this->token_store->clear();

        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE_SLUG . '&sorank_disconnected=1'));
        exit;
    }

    private function save_settings(): void
    {
        // Nonce already verified at the top of handle_actions() via check_admin_referer(self::NONCE_SETTINGS).
        $compat = isset($_POST['sorank_theme_builder_compat']) ? '1' : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        update_option(self::OPTION_THEME_BUILDER_COMPAT, $compat === '1' ? 1 : 0);
        if ($compat === '1') {
            // Articles published before the option was enabled are repaired on the next request.
            delete_option(Sorank_Publisher::OPTION_LAYOUT_REPAIR);
            delete_option(Sorank_Publisher::OPTION_LAYOUT_REPAIR_OFFSET);
        }

        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE_SLUG . '&sorank_settings_saved=1'));
        exit;
    }

    private function set_notice(string $kind, string $message): void
    {
        $this->notice_kind = $kind;
        $this->notice_message = $message;
    }
}
