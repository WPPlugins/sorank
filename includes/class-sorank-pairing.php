<?php
/**
 * OAuth-like pairing flow between the plugin and the Sorank backend.
 *
 * The plugin initiates the pairing by generating a state + PKCE challenge
 * and redirecting the admin browser to Sorank. On return, it exchanges the
 * pairing_code (plus the pre-shared state + verifier) for a long-lived
 * bearer token.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Pairing
{
    public const TRANSIENT_PREFIX = 'sorank_pairing_';
    public const TRANSIENT_TTL = 600; // 10 minutes, must match backend state TTL.
    private const STATE_BYTES = 32;
    private const VERIFIER_BYTES = 64;

    private Sorank_Token_Store $token_store;

    public function __construct(Sorank_Token_Store $token_store)
    {
        $this->token_store = $token_store;
    }

    /**
     * Generate a URL-safe random state nonce (128 base64url chars).
     */
    public function generate_state(): string
    {
        return self::base64url_encode(random_bytes(self::STATE_BYTES));
    }

    /**
     * Generate a URL-safe random code_verifier for PKCE.
     */
    public function generate_code_verifier(): string
    {
        return self::base64url_encode(random_bytes(self::VERIFIER_BYTES));
    }

    /**
     * Derive the code_challenge from a verifier : base64url(SHA256(verifier)).
     */
    public function build_code_challenge(string $code_verifier): string
    {
        return self::base64url_encode(hash('sha256', $code_verifier, true));
    }

    /**
     * Store the pairing session (verifier + return URL) keyed by the state nonce.
     */
    public function store_session(string $state, string $code_verifier, string $return_url): void
    {
        set_transient(
            self::TRANSIENT_PREFIX . $state,
            [
                'code_verifier' => $code_verifier,
                'return_url' => $return_url,
                'created_at' => time(),
            ],
            self::TRANSIENT_TTL
        );
    }

    /**
     * @return array{code_verifier: string, return_url: string, created_at: int}|null
     */
    public function get_session(string $state): ?array
    {
        $stored = get_transient(self::TRANSIENT_PREFIX . $state);
        if (!is_array($stored) || empty($stored['code_verifier']) || !isset($stored['return_url'])) {
            return null;
        }

        return [
            'code_verifier' => (string) $stored['code_verifier'],
            'return_url' => (string) $stored['return_url'],
            'created_at' => (int) ($stored['created_at'] ?? 0),
        ];
    }

    public function clear_session(string $state): void
    {
        delete_transient(self::TRANSIENT_PREFIX . $state);
    }

    /**
     * Build the Sorank authorization URL the browser is redirected to.
     *
     * Uses SORANK_BROWSER_URL when defined (dev setups where the user's
     * browser reaches Sorank on a different URL than the WP server does,
     * e.g. browser -> localhost:3000, WP server -> ngrok tunnel), and
     * falls back to SORANK_API_BASE_URL otherwise (production).
     *
     * @param array<string, string> $params Extra query params merged into the URL.
     */
    public function build_authorize_url(string $site_url, string $state, string $code_challenge, string $return_url): string
    {
        $query = http_build_query([
            'site' => $site_url,
            'state' => $state,
            'code_challenge' => $code_challenge,
            'plugin_version' => SORANK_VERSION,
            'return_url' => $return_url,
        ]);

        $base = defined('SORANK_BROWSER_URL') ? SORANK_BROWSER_URL : SORANK_API_BASE_URL;

        return rtrim($base, '/') . '/integrations/wordpress/pair?' . $query;
    }

    /**
     * Exchange the pairing_code for a long-lived bearer token.
     *
     * @return array{token: string, email: string}|\WP_Error
     */
    public function exchange(string $site_url, string $pairing_code, string $state, string $code_verifier)
    {
        $response = wp_remote_post(
            rtrim(SORANK_API_BASE_URL, '/') . '/api/v1/cms-integrations/wordpress-plugin/exchange',
            [
                'timeout' => 30,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'body' => wp_json_encode([
                    'site_url' => $site_url,
                    'pairing_code' => $pairing_code,
                    'state' => $state,
                    'code_verifier' => $code_verifier,
                    'plugin_version' => SORANK_VERSION,
                ]),
            ]
        );

        if (is_wp_error($response)) {
            return new \WP_Error(
                'sorank_exchange_transport',
                'Could not reach Sorank to complete pairing.',
                ['status' => 502, 'transport_error' => $response->get_error_message()]
            );
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($code < 200 || $code >= 300) {
            $error_code = is_array($body) ? (string) ($body['code'] ?? 'sorank_exchange_failed') : 'sorank_exchange_failed';
            $message = is_array($body) ? (string) ($body['message'] ?? 'Pairing exchange failed.') : 'Pairing exchange failed.';
            return new \WP_Error($error_code, $message, ['status' => $code]);
        }

        // Sorank wraps successful responses in { success: true, data: {...} }.
        $data = is_array($body) && isset($body['data']) && is_array($body['data']) ? $body['data'] : null;

        if ($data === null || empty($data['access_token']) || !isset($data['sorank_user_email'])) {
            return new \WP_Error(
                'sorank_exchange_invalid_response',
                'Sorank returned an invalid response.',
                ['status' => 502]
            );
        }

        return [
            'token' => (string) $data['access_token'],
            'email' => (string) $data['sorank_user_email'],
        ];
    }

    /**
     * Notify Sorank that the user disconnected from the plugin side (best-effort).
     */
    public function notify_disconnect(string $site_url, string $token): void
    {
        wp_remote_post(
            rtrim(SORANK_API_BASE_URL, '/') . '/api/v1/cms-integrations/wordpress-plugin/notify-disconnect',
            [
                'timeout' => 10,
                'blocking' => true,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                ],
                'body' => wp_json_encode(['site_url' => $site_url]),
            ]
        );
    }

    private static function base64url_encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
