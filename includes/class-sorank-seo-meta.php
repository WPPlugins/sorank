<?php
/**
 * Reads and writes per-post SEO metadata for the active SEO plugin, and prints
 * Sorank-managed head tags only where no SEO plugin already owns them.
 *
 * Storage contract:
 * - SEO title, meta description, focus keyword, canonical and noindex are
 *   written to Yoast SEO, Rank Math and Sorank-native post meta together, so a
 *   later SEO-plugin switch keeps the values. Reads return only the active
 *   plugin's value (Sorank-native when neither Yoast SEO nor Rank Math is active).
 * - Sorank-native values (`_sorank_*`) are printed by this class only when no
 *   known SEO plugin is active, otherwise the SEO plugin renders its own keys.
 * - Article JSON-LD is stored in `_sorank_json_ld` and printed in wp_head only
 *   when the active SEO plugin does not already output Article schema.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Seo_Meta
{
    public const PLUGIN_YOAST = 'yoast';
    public const PLUGIN_RANK_MATH = 'rank_math';
    public const PLUGIN_OTHER = 'other';
    public const PLUGIN_NONE = 'none';

    public const META_JSON_LD = '_sorank_json_ld';
    public const META_TITLE = '_sorank_seo_title';
    public const META_DESCRIPTION = '_sorank_meta_description';
    public const META_FOCUS_KEYWORD = '_sorank_focus_keyword';
    public const META_CANONICAL = '_sorank_canonical';
    public const META_NOINDEX = '_sorank_noindex';

    /** Upper bound of a stored JSON-LD document, in encoded bytes. */
    public const JSON_LD_MAX_BYTES = 65536;

    /** @var array<string, array{yoast: string, rank_math: string, native: string}> */
    private const TEXT_KEYS = [
        'title' => [
            'yoast' => '_yoast_wpseo_title',
            'rank_math' => 'rank_math_title',
            'native' => self::META_TITLE,
        ],
        'description' => [
            'yoast' => '_yoast_wpseo_metadesc',
            'rank_math' => 'rank_math_description',
            'native' => self::META_DESCRIPTION,
        ],
        'focus_keyword' => [
            'yoast' => '_yoast_wpseo_focuskw',
            'rank_math' => 'rank_math_focus_keyword',
            'native' => self::META_FOCUS_KEYWORD,
        ],
        'canonical' => [
            'yoast' => '_yoast_wpseo_canonical',
            'rank_math' => 'rank_math_canonical_url',
            'native' => self::META_CANONICAL,
        ],
    ];

    /** Source of the description read from each SEO plugin Sorank reads. */
    private const DESCRIPTION_SOURCES = [
        self::PLUGIN_YOAST => 'yoast_seo_field',
        self::PLUGIN_RANK_MATH => 'rank_math_seo_field',
        self::PLUGIN_NONE => 'sorank_seo_field',
    ];

    /** Source reported when the excerpt approximates the description. */
    public const DESCRIPTION_SOURCE_EXCERPT = 'excerpt_fallback';

    private const YOAST_NOINDEX = '_yoast_wpseo_meta-robots-noindex';
    private const RANK_MATH_ROBOTS = 'rank_math_robots';

    public function register_front_hooks(): void
    {
        add_action('wp_head', [$this, 'print_head_tags'], 20);
        add_filter('pre_get_document_title', [$this, 'filter_document_title'], 20);
        add_filter('get_canonical_url', [$this, 'filter_canonical_url'], 20, 2);
        add_filter('wp_robots', [$this, 'filter_robots'], 20);
    }

    /**
     * Identify the SEO plugin that renders head metadata on this site.
     */
    public function active_plugin(): string
    {
        if (defined('WPSEO_VERSION')) {
            return self::PLUGIN_YOAST;
        }
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) {
            return self::PLUGIN_RANK_MATH;
        }
        if (defined('AIOSEO_VERSION') || defined('SEOPRESS_VERSION') || defined('THE_SEO_FRAMEWORK_VERSION') || defined('SQ_VERSION')) {
            return self::PLUGIN_OTHER;
        }

        return self::PLUGIN_NONE;
    }

    /**
     * Whether the active SEO plugin already prints Article schema for posts.
     * Yoast SEO and Rank Math emit an Article node for posts by default; other
     * known SEO plugins are assumed to do so to avoid duplicate Article nodes.
     * Sites can override the decision with the `sorank_seo_plugin_outputs_article_schema` filter.
     */
    public function seo_plugin_outputs_article_schema(): bool
    {
        $outputs = $this->active_plugin() !== self::PLUGIN_NONE;

        return (bool) apply_filters('sorank_seo_plugin_outputs_article_schema', $outputs, $this->active_plugin());
    }

    /**
     * @return array{plugin: string, title: string, description: string, focus_keyword: string, canonical: string, noindex: bool}
     */
    public function read(int $post_id): array
    {
        $plugin = $this->active_plugin();
        $values = ['plugin' => $plugin];
        foreach (self::TEXT_KEYS as $field => $keys) {
            $values[$field] = $this->read_text($post_id, $keys, $plugin);
        }
        $values['noindex'] = $this->read_noindex($post_id, $plugin);

        /** @var array{plugin: string, title: string, description: string, focus_keyword: string, canonical: string, noindex: bool} $values */
        return $values;
    }

    /**
     * meta_description_source of a read() result, reported by GET /articles and
     * GET /articles/{id}. Only the SEO plugin that renders the head is a source
     * of truth: an empty field or an SEO plugin Sorank does not read reports
     * the excerpt fallback, which Sorank replaces with the rendered head
     * description.
     *
     * @param array{plugin: string, description: string} $seo
     */
    public static function description_source(array $seo): string
    {
        $source = self::DESCRIPTION_SOURCES[$seo['plugin']] ?? self::DESCRIPTION_SOURCE_EXCERPT;
        if ((string) $seo['description'] === '') {
            return self::DESCRIPTION_SOURCE_EXCERPT;
        }

        return $source;
    }

    /**
     * Normalize an SEO text value (title, description, focus keyword) supplied
     * by Sorank: strip markup, collapse line breaks and trim. Unlike
     * sanitize_text_field() it keeps percent sequences, so SEO plugin variables
     * (`%%sitename%%`, `%sep%`) and literal `%20`-like text survive.
     */
    public static function sanitize_text(string $value): string
    {
        return trim(wp_strip_all_tags($value, true));
    }

    /**
     * Write the provided SEO fields; absent keys are left untouched. Values are
     * expected to be validated and sanitized by the caller.
     *
     * @param array<string, mixed> $fields Subset of title, description, focus_keyword, canonical (string) and noindex (bool).
     */
    public function write(int $post_id, array $fields): void
    {
        foreach (self::TEXT_KEYS as $field => $keys) {
            if (!array_key_exists($field, $fields)) {
                continue;
            }
            $value = (string) $fields[$field];
            foreach ($keys as $meta_key) {
                if ($value === '') {
                    delete_post_meta($post_id, $meta_key);
                } else {
                    update_post_meta($post_id, $meta_key, wp_slash($value));
                }
            }
        }

        if (array_key_exists('noindex', $fields)) {
            $noindex = (bool) $fields['noindex'];
            // Yoast: 1 = noindex, 2 = index (explicit override of the post-type default).
            update_post_meta($post_id, self::YOAST_NOINDEX, $noindex ? '1' : '2');
            update_post_meta($post_id, self::RANK_MATH_ROBOTS, $this->rank_math_robots($post_id, $noindex));
            update_post_meta($post_id, self::META_NOINDEX, $noindex ? '1' : '0');
        }
    }

    /**
     * @return array<mixed>|null Stored JSON-LD document, or null when none.
     */
    public function read_json_ld(int $post_id): ?array
    {
        $raw = get_post_meta($post_id, self::META_JSON_LD, true);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<mixed>|null $document Validated JSON-LD document, or null to remove it.
     */
    public function write_json_ld(int $post_id, ?array $document): void
    {
        if ($document === null) {
            delete_post_meta($post_id, self::META_JSON_LD);
            return;
        }
        $encoded = wp_json_encode($document);
        if (is_string($encoded)) {
            update_post_meta($post_id, self::META_JSON_LD, wp_slash($encoded));
        }
    }

    /**
     * Validate a JSON-LD patch value: a JSON object (or list of objects) whose
     * encoded size stays under JSON_LD_MAX_BYTES.
     *
     * @param mixed $value
     */
    public function is_valid_json_ld($value): bool
    {
        if (!is_array($value) || $value === []) {
            return false;
        }
        $is_list = array_keys($value) === range(0, count($value) - 1);
        if ($is_list) {
            foreach ($value as $node) {
                if (!is_array($node) || $node === [] || array_keys($node) === range(0, count($node) - 1)) {
                    return false;
                }
            }
        }
        $encoded = wp_json_encode($value);

        return is_string($encoded) && strlen($encoded) <= self::JSON_LD_MAX_BYTES;
    }

    /**
     * wp_head: Sorank JSON-LD (when no SEO plugin outputs Article schema) and
     * the native meta description (when no SEO plugin is active).
     */
    public function print_head_tags(): void
    {
        if (!is_singular('post')) {
            return;
        }
        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0) {
            return;
        }

        if ($this->active_plugin() === self::PLUGIN_NONE) {
            $description = (string) get_post_meta($post_id, self::META_DESCRIPTION, true);
            if ($description !== '') {
                echo '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
            }
        }

        $document = $this->read_json_ld($post_id);
        if ($document === null || $this->seo_plugin_outputs_article_schema()) {
            return;
        }
        $json = wp_json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        if (!is_string($json)) {
            return;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON encoded with JSON_HEX_TAG/JSON_HEX_AMP, so it cannot close the script element.
        echo '<script type="application/ld+json" class="sorank-schema">' . $json . '</script>' . "\n";
    }

    /**
     * @param string $title
     * @return string
     */
    public function filter_document_title($title)
    {
        $post_id = $this->native_post_id();
        if ($post_id === 0) {
            return $title;
        }
        $native = (string) get_post_meta($post_id, self::META_TITLE, true);

        return $native !== '' ? wp_strip_all_tags($native) : $title;
    }

    /**
     * @param string $canonical
     * @param mixed  $post
     * @return string
     */
    public function filter_canonical_url($canonical, $post = null)
    {
        if ($this->active_plugin() !== self::PLUGIN_NONE || !is_object($post) || !isset($post->ID)) {
            return $canonical;
        }
        $native = (string) get_post_meta((int) $post->ID, self::META_CANONICAL, true);

        return $native !== '' ? esc_url_raw($native) : $canonical;
    }

    /**
     * @param array<string, mixed> $robots
     * @return array<string, mixed>
     */
    public function filter_robots($robots)
    {
        $post_id = $this->native_post_id();
        if ($post_id === 0 || !is_array($robots)) {
            return $robots;
        }
        if (get_post_meta($post_id, self::META_NOINDEX, true) === '1') {
            $robots['noindex'] = true;
            unset($robots['index']);
        }

        return $robots;
    }

    /**
     * Post id whose native values apply to the current front-end request, or 0.
     */
    private function native_post_id(): int
    {
        if ($this->active_plugin() !== self::PLUGIN_NONE || !is_singular('post')) {
            return 0;
        }

        return max(0, (int) get_queried_object_id());
    }

    /**
     * Read the value the site actually renders: the active SEO plugin's key, or
     * the Sorank-native key when Yoast SEO and Rank Math are both inactive. An
     * inactive plugin's leftover value never stands in for the rendered one, so
     * an empty active value reads as empty (and a later restore keeps it empty).
     *
     * @param array{yoast: string, rank_math: string, native: string} $keys
     */
    private function read_text(int $post_id, array $keys, string $plugin): string
    {
        $meta_key = $keys['native'];
        if ($plugin === self::PLUGIN_YOAST) {
            $meta_key = $keys['yoast'];
        } elseif ($plugin === self::PLUGIN_RANK_MATH) {
            $meta_key = $keys['rank_math'];
        }
        $value = get_post_meta($post_id, $meta_key, true);

        return is_string($value) ? $value : '';
    }

    private function read_noindex(int $post_id, string $plugin): bool
    {
        $yoast = (string) get_post_meta($post_id, self::YOAST_NOINDEX, true);
        $robots = get_post_meta($post_id, self::RANK_MATH_ROBOTS, true);
        $rank_math = is_array($robots) && in_array('noindex', $robots, true);
        if ($plugin === self::PLUGIN_YOAST) {
            return $yoast === '1';
        }
        if ($plugin === self::PLUGIN_RANK_MATH) {
            return $rank_math;
        }

        return get_post_meta($post_id, self::META_NOINDEX, true) === '1';
    }

    /**
     * Replace the index directive of Rank Math's robots list, keeping the other
     * directives (nofollow, noarchive...) unchanged.
     *
     * @return array<int, string>
     */
    private function rank_math_robots(int $post_id, bool $noindex): array
    {
        $current = get_post_meta($post_id, self::RANK_MATH_ROBOTS, true);
        $current = is_array($current) ? $current : [];
        $kept = array_values(array_filter($current, static function ($directive): bool {
            return is_string($directive) && $directive !== 'index' && $directive !== 'noindex';
        }));
        array_unshift($kept, $noindex ? 'noindex' : 'index');

        return $kept;
    }
}
