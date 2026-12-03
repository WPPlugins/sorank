<?php
/**
 * Names the cause of a PHP fatal error that ends a Sorank write.
 *
 * A fatal error (time limit, memory, an exception a plugin or the theme does
 * not catch) cannot be caught by the request: WordPress answers it with its
 * generic "critical error" page, which tells Sorank nothing. During a Sorank
 * write the message becomes a short diagnostic instead, for example
 * "sorank_fatal_error reason=time_limit source=plugin:some-plugin", which
 * Sorank logs with the failed attempt. It carries the kind of error and the
 * plugin or theme the failing file belongs to, never the error text or a path.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Fatal_Error_Report
{
    private const PREFIX = 'sorank_fatal_error';

    /** @var callable|string|null The JSON wp_die handler WordPress would use. */
    private static $json_handler = null;

    /** Report the fatal error, if any, of the current request (a Sorank write). */
    public static function watch(): void
    {
        if (has_filter('wp_php_error_message', [self::class, 'message']) === false) {
            add_filter('wp_php_error_message', [self::class, 'message'], 10, 2);
            add_filter('wp_die_json_handler', [self::class, 'json_handler']);
        }
    }

    /**
     * wp_die_json_handler callback: keeps the handler WordPress would use and
     * answers through json_die().
     *
     * @param mixed $handler
     * @return callable
     */
    public static function json_handler($handler)
    {
        self::$json_handler = is_callable($handler) ? $handler : null;

        return [self::class, 'json_die'];
    }

    /**
     * Answers the fatal error of a Sorank write without the error itself:
     * with WP_DEBUG_DISPLAY on (WordPress's default), WordPress would add its
     * text, file and line to the JSON response. Any other wp_die goes through
     * unchanged.
     *
     * @param mixed $message
     * @param mixed $title
     * @param mixed $args
     */
    public static function json_die($message, $title = '', $args = []): void
    {
        if ($message instanceof WP_Error && $message->get_error_code() === 'internal_server_error' &&
            strpos($message->get_error_message(), self::PREFIX . ' ') === 0) {
            $message = new WP_Error('internal_server_error', $message->get_error_message());
        }
        $handler = self::$json_handler ?? (function_exists('_json_wp_die_handler') ? '_json_wp_die_handler' : null);
        if ($handler !== null) {
            call_user_func($handler, $message, $title, $args);
        }
    }

    /**
     * wp_php_error_message callback.
     *
     * @param string $message HTML message WordPress would show.
     * @param mixed  $error   error_get_last() of the fatal error.
     */
    public static function message($message, $error): string
    {
        if (!is_array($error)) {
            return (string) $message;
        }
        $text = (string) ($error['message'] ?? '');
        $reason = 'fatal';
        if (stripos($text, 'Maximum execution time') !== false) {
            $reason = 'time_limit';
        } elseif (stripos($text, 'Allowed memory size') !== false) {
            $reason = 'memory';
        }

        return sprintf('%s reason=%s source=%s', self::PREFIX, $reason, self::source((string) ($error['file'] ?? '')));
    }

    /** The plugin, must-use plugin or theme a file belongs to, or "wordpress". */
    public static function source(string $file): string
    {
        $file = wp_normalize_path($file);
        $roots = [
            'plugin' => defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : '',
            'mu-plugin' => defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : '',
            'theme' => function_exists('get_theme_root') ? (string) get_theme_root() : '',
        ];
        foreach ($roots as $kind => $root) {
            if ($root === '') {
                continue;
            }
            $root = trailingslashit(wp_normalize_path($root));
            if (strpos($file, $root) === 0) {
                $slug = explode('/', substr($file, strlen($root)))[0];
                // A single-file plugin keeps its name without ".php".
                return $kind . ':' . sanitize_key((string) preg_replace('/\.php$/', '', $slug));
            }
        }
        if (defined('ABSPATH') && strpos($file, wp_normalize_path(ABSPATH)) === 0) {
            return 'wordpress';
        }

        return 'unknown';
    }
}
