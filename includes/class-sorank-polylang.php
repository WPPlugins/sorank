<?php
/**
 * Polylang bridge: the language of the posts Sorank writes and of the
 * categories it offers.
 *
 * Without an explicit language Polylang files every post created through the
 * REST API under the site's default language, whatever its text. When that
 * default differs from the article language, the post lands in the wrong
 * language and Polylang, translating the category on the next save, creates a
 * copy of it in the default language. Sorank sends the article language; this
 * bridge maps it to a Polylang language and applies it before the category is
 * saved.
 *
 * Every method is a no-op when Polylang is not active, so sites without it
 * keep the previous behavior.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Polylang
{
    /** @var array<string, callable>|null Polylang API override (tests); null uses the global functions. */
    private ?array $api;

    /**
     * @param array<string, callable>|null $api
     */
    public function __construct(?array $api = null)
    {
        $this->api = $api;
    }

    public function is_active(): bool
    {
        return $this->fn('pll_set_post_language') !== null
            && $this->fn('pll_languages_list') !== null
            && $this->fn('pll_get_term_language') !== null;
    }

    /**
     * Polylang language slug matching a BCP 47 tag ("fr-BE", "fr"), or null
     * when Polylang is inactive or the site has no such language.
     *
     * The exact locale wins ("fr-BE" matches fr_BE), then the base language
     * ("fr-BE" matches fr_FR when the site has no Belgian French), the default
     * language first when several share that base.
     */
    public function resolve_language(string $tag): ?string
    {
        $tag = self::normalize($tag);
        if ($tag === '' || !$this->is_active()) {
            return null;
        }
        $list = $this->fn('pll_languages_list');
        $slugs = (array) $list(['fields' => 'slug']);
        $locales = (array) $list(['fields' => 'locale']);
        if (count($slugs) !== count($locales)) {
            return null;
        }
        $base = self::base($tag);
        $default_language = $this->fn('pll_default_language');
        $default = $default_language !== null ? (string) $default_language('slug') : '';
        $base_match = null;
        foreach ($slugs as $index => $slug) {
            $slug = (string) $slug;
            $locale = self::normalize((string) $locales[$index]);
            if ($locale === $tag || ($locale === '' && self::normalize($slug) === $tag)) {
                return $slug;
            }
            $candidate_base = $locale !== '' ? self::base($locale) : self::base(self::normalize($slug));
            if ($candidate_base === $base && ($base_match === null || $slug === $default)) {
                $base_match = $slug;
            }
        }

        return $base_match;
    }

    /**
     * File a post under a Polylang language. Call it before saving the post's
     * categories so Polylang keeps them in that language.
     *
     * An existing post linked to translations keeps its language: moving it
     * would break the translation group the site owner built.
     */
    public function set_post_language(int $post_id, string $slug, bool $existing = false): void
    {
        if ($post_id <= 0 || $slug === '' || !$this->is_active()) {
            return;
        }
        $translations = $this->fn('pll_get_post_translations');
        if ($existing && $translations !== null && count((array) $translations($post_id)) > 1) {
            return;
        }
        $set = $this->fn('pll_set_post_language');
        $set($post_id, $slug);
    }

    /**
     * Slug of the site's default language, the one Polylang gives a post saved
     * without an explicit language; '' without Polylang.
     */
    public function default_language(): string
    {
        $get = $this->fn('pll_default_language');
        if (!$this->is_active() || $get === null) {
            return '';
        }

        return (string) $get('slug');
    }

    /**
     * The post's Polylang language slug, or '' when unknown.
     */
    public function post_language(int $post_id): string
    {
        $get = $this->fn('pll_get_post_language');
        if ($post_id <= 0 || !$this->is_active() || $get === null) {
            return '';
        }

        return (string) $get($post_id, 'slug');
    }

    /**
     * The category in the post language: the category itself when it has that
     * language or none, its Polylang translation when one exists, otherwise the
     * site's default category in that language. Saving a category of another
     * language without translation would make Polylang create a copy of it in
     * the post language, the stray category this bridge exists to prevent.
     */
    public function category_for_language(int $category_id, string $slug): int
    {
        $get = $this->fn('pll_get_term');
        if ($category_id <= 0 || $slug === '' || !$this->is_active() || $get === null) {
            return $category_id;
        }
        $translated = (int) $get($category_id, $slug);
        if ($translated > 0) {
            return $translated;
        }
        $language = $this->fn('pll_get_term_language');
        $category_language = (string) $language($category_id, 'slug');
        if ($category_language === '' || $category_language === $slug) {
            return $category_id;
        }
        $option = $this->fn('get_option');
        $default = $option !== null ? (int) $option('default_category') : 0;
        $default_translated = $default > 0 ? (int) $get($default, $slug) : 0;

        return $default_translated > 0 ? $default_translated : $category_id;
    }

    /**
     * BCP 47 tag of a category's language ("fr-BE"), or '' when unknown.
     */
    public function term_language(int $term_id): string
    {
        if ($term_id <= 0 || !$this->is_active()) {
            return '';
        }
        $get = $this->fn('pll_get_term_language');
        $locale = (string) $get($term_id, 'locale');

        return str_replace('_', '-', $locale);
    }

    /**
     * get_categories() arguments covering every language: an explicit empty
     * `lang` keeps Polylang from narrowing the list to a current language.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function all_languages_args(array $args): array
    {
        if ($this->is_active()) {
            $args['lang'] = '';
        }

        return $args;
    }

    private function fn(string $name): ?callable
    {
        if ($this->api !== null) {
            return $this->api[$name] ?? null;
        }

        return function_exists($name) ? $name : null;
    }

    private static function normalize(string $tag): string
    {
        return strtolower(str_replace('_', '-', trim($tag)));
    }

    private static function base(string $tag): string
    {
        $parts = explode('-', $tag, 2);

        return $parts[0];
    }
}
