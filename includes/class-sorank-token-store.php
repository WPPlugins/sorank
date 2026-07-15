<?php
/**
 * Persistence layer for the Sorank bearer token and connection metadata.
 *
 * The token is encrypted with Sorank_Encryption before being written to wp_options.
 * All options are registered with autoload=no because they are only read when
 * Sorank calls the plugin (which is infrequent compared to a normal page load).
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Token_Store
{
    public const OPTION_TOKEN = 'sorank_access_token';
    public const OPTION_EMAIL = 'sorank_connected_email';
    public const OPTION_CONNECTED_AT = 'sorank_connected_at';
    public const OPTION_SITE_URL = 'sorank_connected_site_url';

    private Sorank_Encryption $encryption;

    public function __construct(Sorank_Encryption $encryption)
    {
        $this->encryption = $encryption;
    }

    /**
     * Persist a freshly-issued bearer token and connection metadata.
     *
     * Returns false when encryption is unavailable (e.g., AUTH_KEY is empty
     * or openssl extension missing); the admin page surfaces this as an error.
     */
    public function save(string $token, string $sorank_email, string $site_url): bool
    {
        $encrypted = $this->encryption->encrypt($token);
        if ($encrypted === null) {
            return false;
        }

        update_option(self::OPTION_TOKEN, $encrypted, false);
        update_option(self::OPTION_EMAIL, sanitize_email($sorank_email), false);
        update_option(self::OPTION_SITE_URL, esc_url_raw($site_url), false);
        update_option(self::OPTION_CONNECTED_AT, time(), false);

        return true;
    }

    public function clear(): void
    {
        delete_option(self::OPTION_TOKEN);
        delete_option(self::OPTION_EMAIL);
        delete_option(self::OPTION_SITE_URL);
        delete_option(self::OPTION_CONNECTED_AT);
    }

    public function get_token(): ?string
    {
        $stored = get_option(self::OPTION_TOKEN, '');
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        $plaintext = $this->encryption->decrypt($stored);
        if ($plaintext === null) {
            return null;
        }
        // Transparent migration: the ciphertext was readable only via the
        // legacy AUTH_KEY-derived key. Re-encrypt with the stable per-install
        // secret so the next decrypt is fast and survives AUTH_KEY rotation.
        // Failure to re-save is logged but never breaks the current read —
        // the user keeps a working integration even on a half-migrated site.
        if ($this->encryption->was_last_decrypt_legacy()) {
            $reencrypted = $this->encryption->encrypt($plaintext);
            if ($reencrypted !== null) {
                update_option(self::OPTION_TOKEN, $reencrypted, false);
            } elseif (function_exists('error_log')) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational migration failure, not debug output.
                error_log('[Sorank] Failed to re-encrypt legacy token to primary scheme');
            }
        }
        return $plaintext;
    }

    public function is_connected(): bool
    {
        return $this->get_token() !== null;
    }

    /**
     * @return array{email: string, site_url: string, connected_at: int}|null
     */
    public function get_connection_info(): ?array
    {
        if (!$this->is_connected()) {
            return null;
        }

        return [
            'email' => (string) get_option(self::OPTION_EMAIL, ''),
            'site_url' => (string) get_option(self::OPTION_SITE_URL, ''),
            'connected_at' => (int) get_option(self::OPTION_CONNECTED_AT, 0),
        ];
    }

    /**
     * Constant-time verification of a provided bearer token.
     *
     * Must use hash_equals to defeat timing attacks on the comparison.
     */
    public function validate(string $provided): bool
    {
        if ($provided === '') {
            return false;
        }

        $stored = $this->get_token();
        if ($stored === null) {
            return false;
        }

        return hash_equals($stored, $provided);
    }
}
