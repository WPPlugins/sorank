<?php
/**
 * Serves the site's IndexNow key file at /<key>.txt.
 *
 * IndexNow (Bing, Yandex, Seznam, Naver, Yep, Amazon) proves that a submitter
 * owns a host by fetching https://<host>/<key>.txt. Sorank sends the key of this
 * connection in the X-Sorank-IndexNow-Key header on every authenticated call;
 * the plugin keeps the last valid key and answers that exact path with the key
 * alone, so Sorank can notify IndexNow of every article it publishes here.
 *
 * Only the exact path of the stored key is served: the key files of other
 * IndexNow plugins (Rank Math, Microsoft IndexNow, ...) use their own key and
 * keep working, and every other request follows the normal WordPress flow.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_IndexNow
{
    public const OPTION_KEY = 'sorank_indexnow_key';

    public const QUERY_VAR = 'sorank_indexnow_key';

    /** Request header carrying the key on authenticated Sorank calls. */
    public const HEADER = 'x-sorank-indexnow-key';

    /** IndexNow key format: 8 to 128 characters among a-z, A-Z, 0-9 and "-". */
    private const KEY_PATTERN = '/^[A-Za-z0-9-]{8,128}$/';

    /** Short shared cache: the key changes only when the site is reconnected. */
    private const CACHE_SECONDS = 300;

    public function register_hooks(): void
    {
        add_action('init', [$this, 'add_rewrite_rule']);
        add_filter('query_vars', [$this, 'add_query_var']);
        add_action('parse_request', [$this, 'maybe_serve'], 0);
    }

    /**
     * @param mixed $key
     */
    public static function is_valid_key($key): bool
    {
        return is_string($key) && preg_match(self::KEY_PATTERN, $key) === 1;
    }

    public function get_key(): string
    {
        $key = get_option(self::OPTION_KEY, '');
        return self::is_valid_key($key) ? (string) $key : '';
    }

    /**
     * Rewrite rule for the stored key only, so no other .txt file is captured.
     */
    public function add_rewrite_rule(): void
    {
        $key = $this->get_key();
        if ($key === '') {
            return;
        }
        add_rewrite_rule(self::rewrite_regex($key), 'index.php?' . self::QUERY_VAR . '=' . $key, 'top');
    }

    /**
     * @param mixed $vars
     * @return array<int, mixed>
     */
    public function add_query_var($vars): array
    {
        $vars = is_array($vars) ? $vars : [];
        $vars[] = self::QUERY_VAR;
        return $vars;
    }

    /**
     * Stores the key received on an authenticated Sorank request. Invalid or
     * unchanged values are ignored; a new key regenerates the rewrite rules.
     *
     * @param mixed $raw Header value, null when absent.
     */
    public function remember_key($raw): bool
    {
        if (!is_string($raw)) {
            return false;
        }
        $key = trim($raw);
        if (!self::is_valid_key($key)) {
            return false;
        }
        $previous = $this->get_key();
        if ($key === $previous) {
            return false;
        }
        update_option(self::OPTION_KEY, $key, true);
        $this->refresh_rewrite_rules($previous, $key);
        return true;
    }

    /**
     * Replaces the previous key's rule (registered on init from the stored
     * option) with the new one, then rewrites the stored rules.
     */
    private function refresh_rewrite_rules(string $previous, string $key): void
    {
        global $wp_rewrite;
        if ($previous !== '' && is_object($wp_rewrite) && isset($wp_rewrite->extra_rules_top) && is_array($wp_rewrite->extra_rules_top)) {
            unset($wp_rewrite->extra_rules_top[self::rewrite_regex($previous)]);
        }
        add_rewrite_rule(self::rewrite_regex($key), 'index.php?' . self::QUERY_VAR . '=' . $key, 'top');
        flush_rewrite_rules(false);
    }

    /**
     * Answers the key file when the request targets it: through the rewrite
     * rule (query var) or, when the rules are not regenerated yet or the site
     * uses plain permalinks, by the exact request path.
     *
     * @param mixed $wp The WP instance passed by parse_request.
     */
    public function maybe_serve($wp): void
    {
        $key = $this->get_key();
        if ($key === '') {
            return;
        }
        $query_var = '';
        if (is_object($wp) && isset($wp->query_vars) && is_array($wp->query_vars) && isset($wp->query_vars[self::QUERY_VAR])) {
            // A public query var may arrive as an array (?sorank_indexnow_key[]=x).
            $value = $wp->query_vars[self::QUERY_VAR];
            $query_var = is_string($value) ? $value : '';
        }
        $path = '';
        if (isset($_SERVER['REQUEST_URI'])) {
            $path = (string) wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH);
        }
        if (!$this->matches($key, $query_var, $path)) {
            return;
        }
        $this->send($key);
    }

    /**
     * A request matches when the rewrite rule set our query var to the stored
     * key, or when its path is exactly /<key>.txt under the site home.
     */
    public function matches(string $key, string $query_var, string $path): bool
    {
        if ($query_var !== '') {
            return hash_equals($key, $query_var);
        }
        return $path !== '' && $path === $this->key_file_path($key);
    }

    public function key_file_path(string $key): string
    {
        $home_path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        return rtrim($home_path, '/') . '/' . $key . '.txt';
    }

    /**
     * Sends the key alone as text/plain and ends the request.
     */
    protected function send(string $key): void
    {
        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=' . self::CACHE_SECONDS);
        header('X-Robots-Tag: noindex');
        echo esc_html($key);
        exit;
    }

    private static function rewrite_regex(string $key): string
    {
        return '^' . $key . '\.txt$';
    }
}
