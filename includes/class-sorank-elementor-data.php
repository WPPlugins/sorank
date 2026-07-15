<?php
/**
 * Generates a minimal valid Elementor document structure from raw HTML.
 *
 * Elementor stores page-builder content as a JSON document in the
 * `_elementor_data` post meta. When that meta is empty (`[]`) while
 * `_elementor_edit_mode` is set to `builder`, Elementor takes over the
 * rendering of the post and shows an empty page: the theme template is
 * bypassed, images are missing, typography is gone.
 *
 * We generate the same structure Elementor itself produces when a user
 * opens a classic post with "Edit with Elementor": a single section with
 * one full-width column containing one text-editor widget that wraps the
 * article HTML. Elementor renders through the theme integration, images
 * appear, theme styles apply.
 *
 * The structure (section > column > text-editor) has been stable in
 * Elementor for years. We never call Elementor PHP classes, we only
 * write the well-known data shape to post meta, so this class works
 * without Elementor being loaded in the REST API request context.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Elementor_Data
{
    public function is_active(): bool
    {
        return defined('ELEMENTOR_VERSION');
    }

    public function current_version(): string
    {
        return defined('ELEMENTOR_VERSION') ? (string) constant('ELEMENTOR_VERSION') : '';
    }

    /**
     * Build a JSON-encoded Elementor document wrapping $html in a
     * single text-editor widget.
     *
     * The returned value is the raw JSON string. Callers MUST pass it
     * through wp_slash() before update_post_meta, otherwise WordPress'
     * internal wp_unslash strips the JSON escape backslashes and
     * corrupts the document.
     */
    public function build_for_html(string $html): string
    {
        $document = [
            [
                'id' => $this->generate_id(),
                'elType' => 'section',
                'settings' => [
                    'structure' => '10',
                ],
                'isInner' => false,
                'elements' => [
                    [
                        'id' => $this->generate_id(),
                        'elType' => 'column',
                        'settings' => [
                            '_column_size' => 100,
                            '_inline_size' => null,
                        ],
                        'isInner' => false,
                        'elements' => [
                            [
                                'id' => $this->generate_id(),
                                'elType' => 'widget',
                                'widgetType' => 'text-editor',
                                'settings' => [
                                    'editor' => $html,
                                ],
                                'isInner' => false,
                                'elements' => [],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $encoded = wp_json_encode($document);
        return is_string($encoded) ? $encoded : '[]';
    }

    /**
     * Generate a 7-character lowercase hex id matching Elementor's own
     * element id format (e.g. `a1b2c3d`).
     */
    protected function generate_id(): string
    {
        try {
            $bytes = random_bytes(4);
        } catch (\Throwable $e) {
            $bytes = pack('N', wp_rand()) . pack('N', wp_rand());
        }
        return substr(bin2hex($bytes), 0, 7);
    }
}
