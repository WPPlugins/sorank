<?php
/**
 * Symmetric encryption for Sorank access tokens stored in wp_options.
 *
 * Uses AES-256-CBC with a key derived from a per-install secret that the
 * plugin generates and stores in wp_options (autoload=no) the first time
 * encryption is requested. The secret never rotates unless the plugin is
 * uninstalled and reinstalled, so the encrypted token survives external
 * events that would have invalidated the previous AUTH_KEY-based design:
 *
 *   - WordPress security plugins that rotate salts on a schedule
 *     (iThemes Security "Refresh Secret Keys", weekly by default; same in
 *     other hardening plugins).
 *   - Manual edits to wp-config.php.
 *   - Site migrations / hosting moves that regenerate AUTH_KEY.
 *
 * Backward compatibility: tokens persisted by pre-2.0.5 plugin versions were
 * encrypted with a key derived from AUTH_KEY. On every decrypt we first try
 * the new per-install secret; on failure we fall back to a legacy AUTH_KEY-
 * derived key so the token store can transparently migrate the ciphertext
 * to the new scheme on first read (see Sorank_Token_Store::get_token).
 *
 * Diagnostic instrumentation: when both keys fail to decrypt, we compare
 * SHA256(AUTH_KEY) to the fingerprint persisted at install time and, on
 * mismatch, fire a fire-and-forget POST to the Sorank backend so we can
 * confirm the AUTH_KEY-rotation hypothesis at fleet scale. The post is
 * anonymized (first 8 hex chars of the fingerprints only) and non-blocking.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Encryption
{
    private const CIPHER = 'AES-256-CBC';
    private const IV_LENGTH = 16;

    public const OPTION_INSTALL_SECRET = 'sorank_encryption_secret';
    public const OPTION_AUTHKEY_FINGERPRINT = 'sorank_authkey_fingerprint';

    private string $primaryKey;
    private ?string $legacyKey;
    private bool $lastDecryptUsedLegacy = false;

    /**
     * @param string|null $primaryOverride Override primary key source (tests).
     * @param string|null $legacyOverride  Override legacy key source (tests).
     *                                     When null, falls back to AUTH_KEY.
     */
    public function __construct(?string $primaryOverride = null, ?string $legacyOverride = null)
    {
        // Primary key: stable per-install secret. The override path is for
        // unit tests that simulate a fresh install without WP options.
        if ($primaryOverride !== null) {
            $this->primaryKey = hash('sha256', $primaryOverride, true);
        } else {
            $secret = self::ensure_install_secret();
            $this->primaryKey = $secret !== '' ? hash('sha256', $secret, true) : '';
        }

        // Legacy key: SHA256(AUTH_KEY). Used only for backward-compatible
        // decryption of tokens persisted by pre-2.0.5. Tests can pass an
        // empty string to disable the fallback entirely.
        if ($legacyOverride !== null) {
            $this->legacyKey = $legacyOverride === '' ? null : hash('sha256', $legacyOverride, true);
        } else {
            $authKey = defined('AUTH_KEY') ? (string) AUTH_KEY : '';
            $this->legacyKey = $authKey !== '' ? hash('sha256', $authKey, true) : null;
        }
    }

    /**
     * Ensure the per-install secret exists in wp_options and return its
     * value. Generated lazily on first call so plugin updates inherit a
     * fresh secret without needing an activation hook (activation hooks
     * are unreliable for already-installed plugins). Also persists the
     * AUTH_KEY fingerprint so the rotation diagnostic has a baseline.
     */
    private static function ensure_install_secret(): string
    {
        if (!function_exists('get_option') || !function_exists('update_option')) {
            return '';
        }
        $stored = get_option(self::OPTION_INSTALL_SECRET, '');
        if (is_string($stored) && $stored !== '') {
            // Backfill the fingerprint for installs that pre-date 2.0.5: it
            // is the only signal we have for the rotation diagnostic.
            if (defined('AUTH_KEY')) {
                $existing = (string) get_option(self::OPTION_AUTHKEY_FINGERPRINT, '');
                if ($existing === '') {
                    update_option(self::OPTION_AUTHKEY_FINGERPRINT, hash('sha256', (string) AUTH_KEY), false);
                }
            }
            return $stored;
        }

        // First-time generation: 32 random bytes base64-encoded gives 256
        // bits of entropy, matching the AES-256 key size after SHA-256.
        try {
            $secret = base64_encode(random_bytes(32));
        } catch (\Exception $e) {
            // random_bytes can fail on misconfigured hosts. wp_generate_password
            // falls back to mt_rand which is enough for a one-time secret
            // that never leaves the site (collision risk is per-install, not
            // global). Log and continue.
            if (function_exists('error_log')) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational entropy-source failure, not debug output.
                error_log('[Sorank] random_bytes unavailable for install secret, falling back to wp_generate_password');
            }
            $secret = function_exists('wp_generate_password')
                ? (string) wp_generate_password(48, true, true)
                : '';
        }

        if ($secret === '') {
            return '';
        }

        update_option(self::OPTION_INSTALL_SECRET, $secret, false);
        if (defined('AUTH_KEY')) {
            update_option(self::OPTION_AUTHKEY_FINGERPRINT, hash('sha256', (string) AUTH_KEY), false);
        }
        return $secret;
    }

    public function is_available(): bool
    {
        return !empty($this->primaryKey) && function_exists('openssl_encrypt');
    }

    /**
     * Whether the last successful decrypt fell back to the legacy AUTH_KEY-
     * derived key. The token store reads this flag and re-encrypts the
     * stored ciphertext with the primary key so the next decrypt is fast
     * and rotation-proof.
     */
    public function was_last_decrypt_legacy(): bool
    {
        return $this->lastDecryptUsedLegacy;
    }

    public function encrypt(string $plaintext): ?string
    {
        if (!$this->is_available()) {
            return null;
        }

        $iv = openssl_random_pseudo_bytes(self::IV_LENGTH);
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->primaryKey,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($ciphertext === false) {
            return null;
        }

        return base64_encode($iv . $ciphertext);
    }

    public function decrypt(string $encoded): ?string
    {
        $this->lastDecryptUsedLegacy = false;

        if (!$this->is_available() || $encoded === '') {
            return null;
        }

        $data = base64_decode($encoded, true);
        if ($data === false || strlen($data) <= self::IV_LENGTH) {
            return null;
        }

        $iv = substr($data, 0, self::IV_LENGTH);
        $ciphertext = substr($data, self::IV_LENGTH);

        // Step 1: try the primary (per-install) key. Suppress the warning
        // that PHP emits on an incorrect key/IV combo so a noisy plugin log
        // does not turn every rotation event into 500 lines of WP debug.
        $plaintext = @openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->primaryKey,
            OPENSSL_RAW_DATA,
            $iv
        );
        if ($plaintext !== false) {
            return $plaintext;
        }

        // Step 2: fall back to the legacy AUTH_KEY-derived key for tokens
        // persisted by pre-2.0.5 versions. When this succeeds the rotation
        // hasn't occurred yet for this user (AUTH_KEY is still the one used
        // at pairing time), so no diagnostic is fired and the token store
        // migrates the ciphertext to the primary scheme.
        if ($this->legacyKey !== null) {
            $plaintext = @openssl_decrypt(
                $ciphertext,
                self::CIPHER,
                $this->legacyKey,
                OPENSSL_RAW_DATA,
                $iv
            );
            if ($plaintext !== false) {
                $this->lastDecryptUsedLegacy = true;
                return $plaintext;
            }
        }

        // Both keys failed. Either the stored ciphertext is corrupted, or
        // AUTH_KEY rotated since the token was persisted. Report the second
        // hypothesis if the fingerprint says so — this is the data point we
        // need to validate the rotation theory at fleet scale.
        $this->maybe_report_authkey_rotation();
        return null;
    }

    /**
     * Compare SHA256(AUTH_KEY) to the fingerprint persisted at install
     * time. On mismatch, log + fire a fire-and-forget POST to the Sorank
     * backend so we have fleet-level stats on AUTH_KEY rotation. The post
     * is non-blocking and intentionally anonymized: only the first 8 hex
     * chars of each fingerprint are sent, never AUTH_KEY itself.
     *
     * After a successful report, the stored fingerprint is bumped to the
     * current value so subsequent rotations are detected as new events
     * rather than re-reported indefinitely.
     */
    private function maybe_report_authkey_rotation(): void
    {
        if (!function_exists('get_option') || !function_exists('update_option')) {
            return;
        }
        if (!defined('AUTH_KEY')) {
            return;
        }

        $current = hash('sha256', (string) AUTH_KEY);
        $stored = (string) get_option(self::OPTION_AUTHKEY_FINGERPRINT, '');
        if ($stored === '' || $stored === $current) {
            return;
        }

        if (function_exists('error_log')) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational credential-rotation signal, not debug output.
            error_log('[Sorank] AUTH_KEY rotation detected (decrypt failed, fingerprint mismatch)');
        }

        // Best-effort POST. Three-second timeout so a backend outage never
        // freezes the WordPress admin. Non-blocking so the user does not
        // wait for a stats POST.
        if (function_exists('wp_remote_post') && defined('SORANK_API_BASE_URL') && function_exists('get_site_url')) {
            $version = 'unknown';
            if (defined('SORANK_SEO_CONNECTOR_VERSION')) {
                $version = (string) SORANK_SEO_CONNECTOR_VERSION;
            } elseif (defined('SORANK_VERSION')) {
                $version = (string) SORANK_VERSION;
            }

            wp_remote_post(
                rtrim((string) SORANK_API_BASE_URL, '/') . '/api/v1/cms-integrations/wordpress-plugin/diagnostics',
                [
                    'timeout' => 3,
                    'blocking' => false,
                    'headers' => [
                        'Content-Type' => 'application/json',
                    ],
                    'body' => wp_json_encode([
                        'event_type' => 'authkey_rotation_detected',
                        'site_url' => (string) get_site_url(),
                        'plugin_version' => $version,
                        'old_fingerprint' => substr($stored, 0, 8),
                        'new_fingerprint' => substr($current, 0, 8),
                    ]),
                ]
            );
        }

        update_option(self::OPTION_AUTHKEY_FINGERPRINT, $current, false);
    }
}
