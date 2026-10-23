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
    /** Patch refused because the patched body no longer maps onto the widgets. */
    public const ERROR_WIDGET_MISMATCH = 'elementor_widgets_mismatch';

    private const MARKER_OPEN = '<!--sorank-elementor:';
    private const MARKER_CLOSE = '<!--/sorank-elementor:';
    private const SEGMENT_PATTERN = '#<!--sorank-elementor:([A-Za-z0-9_-]{1,64})-->(.*?)<!--/sorank-elementor:\1-->#s';
    /** Heading tags Elementor offers (header_size). */
    private const HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p'];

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
     * Patchable HTML of an Elementor document built in the Elementor editor
     * (plugin 2.4.0): every supported widget (text-editor, heading, image)
     * whose content is static, in document order, each wrapped between
     * `<!--sorank-elementor:ID-->` and `<!--/sorank-elementor:ID-->` markers
     * so a patched copy maps back to its widget. Other widgets are left out
     * and never touched. Null when the document has no supported widget or
     * two widgets share an id.
     *
     * @param array<mixed> $document Decoded `_elementor_data`.
     */
    public function compose_widget_html(array $document): ?string
    {
        $widgets = $this->patchable_widgets($document);
        if ($widgets === null || $widgets === []) {
            return null;
        }
        $segments = [];
        foreach ($widgets as $id => $widget) {
            $segments[] = self::MARKER_OPEN . $id . '-->' . $this->widget_html($widget) . self::MARKER_CLOSE . $id . '-->';
        }

        return implode("\n", $segments);
    }

    /**
     * Map a patched copy of compose_widget_html() back onto the document.
     * Only the widget settings whose rendered value changed are written;
     * unsupported widgets and unchanged widgets stay byte-identical. The
     * patched HTML must keep every widget segment, in any order, with nothing
     * outside them, otherwise nothing is applied.
     *
     * @param array<mixed> $document Decoded `_elementor_data`.
     * @return array{document: array<mixed>, changed: bool, attachment_alts: array<int, string>}|\WP_Error
     *         attachment_alts holds the alt text to store on image attachments
     *         (Elementor renders an attachment image with the attachment's alt).
     */
    public function apply_widget_html(array $document, string $html)
    {
        $widgets = $this->patchable_widgets($document);
        if ($widgets === null || $widgets === []) {
            return $this->mismatch('This Elementor document has no patchable widget.');
        }
        if (preg_match_all(self::SEGMENT_PATTERN, $html, $matches, PREG_SET_ORDER) === false) {
            return $this->mismatch('The patched body could not be read.');
        }
        $outside = preg_replace(self::SEGMENT_PATTERN, '', $html);
        if (!is_string($outside) || trim($outside) !== '') {
            return $this->mismatch('The patched body has content outside the Elementor widgets.');
        }
        $segments = [];
        foreach ($matches as $match) {
            if (isset($segments[$match[1]]) || !isset($widgets[$match[1]])) {
                return $this->mismatch('The patched body does not match the Elementor widgets.');
            }
            $segments[$match[1]] = $match[2];
        }
        if (count($segments) !== count($widgets)) {
            return $this->mismatch('The patched body is missing Elementor widgets.');
        }

        $updates = [];
        $attachment_alts = [];
        foreach ($widgets as $id => $widget) {
            $settings = $this->patched_settings($widget, $segments[$id], $attachment_alts);
            if (is_wp_error($settings)) {
                return $settings;
            }
            if ($settings !== null) {
                $updates[$id] = $settings;
            }
        }

        return [
            'document' => $updates === [] ? $document : $this->replace_settings($document, $updates),
            'changed' => $updates !== [] || $attachment_alts !== [],
            'attachment_alts' => $attachment_alts,
        ];
    }

    /**
     * Supported widgets with static content, keyed by element id in document
     * order. Null when an id is duplicated (the mapping would be ambiguous).
     *
     * @param mixed $elements
     * @return array<string, array<string, mixed>>|null
     */
    private function patchable_widgets($elements): ?array
    {
        $widgets = [];

        return $this->collect_widgets($elements, $widgets) ? $widgets : null;
    }

    /**
     * Depth-first walk in document order; false on a duplicated widget id.
     *
     * @param mixed                               $elements
     * @param array<string, array<string, mixed>> $widgets
     */
    private function collect_widgets($elements, array &$widgets): bool
    {
        if (!is_array($elements)) {
            return true;
        }
        foreach ($elements as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['elType'] ?? '') === 'widget' && $this->is_patchable_widget($node)) {
                $id = (string) $node['id'];
                if (isset($widgets[$id])) {
                    return false;
                }
                $widgets[$id] = $node;
                continue;
            }
            // Containers, sections, columns and nested widgets (tabs...) hold widgets too.
            if (!$this->collect_widgets($node['elements'] ?? null, $widgets)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function is_patchable_widget(array $node): bool
    {
        $id = $node['id'] ?? null;
        $settings = $node['settings'] ?? [];
        if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1 || !is_array($settings)) {
            return false;
        }
        // Dynamic tags (post title, ACF field...) render a value that is not stored in the widget.
        $dynamic = isset($settings['__dynamic__']) && is_array($settings['__dynamic__']) ? $settings['__dynamic__'] : [];
        switch ($node['widgetType'] ?? '') {
            case 'text-editor':
                return is_string($settings['editor'] ?? null) && !isset($dynamic['editor']);
            case 'heading':
                return is_string($settings['title'] ?? null) && !isset($dynamic['title']) && !isset($dynamic['link'])
                    && in_array($this->heading_tag($settings), self::HEADING_TAGS, true);
            case 'image':
                $image = $settings['image'] ?? null;

                return is_array($image) && is_string($image['url'] ?? null) && $image['url'] !== ''
                    && !isset($dynamic['image']) && !isset($dynamic['link']);
            default:
                return false;
        }
    }

    /**
     * @param array<string, mixed> $widget
     */
    private function widget_html(array $widget): string
    {
        $settings = $widget['settings'];
        switch ($widget['widgetType']) {
            case 'heading':
                $tag = $this->heading_tag($settings);
                $href = $this->link_url($settings['link'] ?? null);
                $inner = $href !== '' ? '<a href="' . $this->attr($href) . '">' . $settings['title'] . '</a>' : $settings['title'];

                return '<' . $tag . '>' . $inner . '</' . $tag . '>';
            case 'image':
                $image = $this->image_state($settings);
                $img = '<img src="' . $this->attr($image['src']) . '" alt="' . $this->attr($image['alt']) . '">';

                return $image['href'] !== '' ? '<a href="' . $this->attr($image['href']) . '">' . $img . '</a>' : $img;
            default:
                return (string) $settings['editor'];
        }
    }

    /**
     * New settings of a widget from its patched segment, null when unchanged.
     *
     * @param array<string, mixed> $widget
     * @param array<int, string>   $attachment_alts
     * @return array<string, mixed>|null|\WP_Error
     */
    private function patched_settings(array $widget, string $segment, array &$attachment_alts)
    {
        $settings = $widget['settings'];
        switch ($widget['widgetType']) {
            case 'heading':
                return $this->patched_heading($settings, $segment);
            case 'image':
                return $this->patched_image($settings, $segment, $attachment_alts);
            default:
                if ($segment === $settings['editor']) {
                    return null;
                }
                if (trim($segment) === '') {
                    return $this->mismatch('An Elementor text widget cannot be emptied.');
                }
                $settings['editor'] = $this->filtered_html($segment);

                return $settings;
        }
    }

    /**
     * Patched widget HTML goes straight into _elementor_data, outside the
     * post save filters: apply the kses filtering WordPress gives a post
     * saved by a user without the unfiltered_html capability.
     */
    private function filtered_html(string $html): string
    {
        return current_user_can('unfiltered_html') ? $html : wp_kses_post($html);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>|null|\WP_Error
     */
    private function patched_heading(array $settings, string $segment)
    {
        if (preg_match('#^\s*<(' . implode('|', self::HEADING_TAGS) . ')\b[^>]*>(.*)</\1>\s*$#is', $segment, $match) !== 1) {
            return $this->mismatch('A patched Elementor heading is not a single heading element.');
        }
        $tag = strtolower($match[1]);
        $inner = $match[2];
        if (stripos($inner, '</' . $tag) !== false) {
            return $this->mismatch('A patched Elementor heading is not a single heading element.');
        }
        $href = '';
        if (preg_match('#^\s*<a\b([^>]*)>((?:(?!</a>).)*)</a>\s*$#is', $inner, $link) === 1) {
            $href = $this->attr_value($link[1], 'href');
            $inner = $link[2];
        }
        if (trim($inner) === '') {
            return $this->mismatch('An Elementor heading cannot be emptied.');
        }

        $changed = false;
        if ($tag !== $this->heading_tag($settings)) {
            $settings['header_size'] = $tag;
            $changed = true;
        }
        if ($inner !== $settings['title']) {
            $settings['title'] = $this->filtered_html($inner);
            $changed = true;
        }
        if ($href !== $this->link_url($settings['link'] ?? null)) {
            $settings['link'] = $this->with_link_url($settings['link'] ?? null, $href);
            $changed = true;
        }

        return $changed ? $settings : null;
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<int, string>   $attachment_alts
     * @return array<string, mixed>|null|\WP_Error
     */
    private function patched_image(array $settings, string $segment, array &$attachment_alts)
    {
        $pattern = '#^\s*(?:<a\b([^>]*)>\s*)?<img\b([^>]*)>(?(1)\s*</a>)\s*$#is';
        if (preg_match($pattern, $segment, $match) !== 1) {
            return $this->mismatch('A patched Elementor image is not a single image.');
        }
        $href = $match[1] !== '' ? $this->attr_value($match[1], 'href') : '';
        $src = $this->attr_value($match[2], 'src');
        $alt = $this->attr_value($match[2], 'alt');
        if ($src === '') {
            return $this->mismatch('A patched Elementor image has no source.');
        }

        $current = $this->image_state($settings);
        $changed = false;
        $image = $settings['image'];
        $attachment_id = isset($image['id']) && is_numeric($image['id']) ? (int) $image['id'] : 0;
        if ($src !== $current['src']) {
            // A replaced image (compressed copy) is a Media Library upload or an external URL.
            $attachment_id = (int) attachment_url_to_postid($src);
            $image['url'] = $src;
            $image['id'] = $attachment_id > 0 ? $attachment_id : '';
            $settings['image'] = $image;
            $changed = true;
        }
        $live_alt = $attachment_id > 0 ? (string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true) : (string) ($image['alt'] ?? '');
        if ($alt !== $live_alt) {
            $alt = sanitize_text_field($alt);
            if ($attachment_id > 0) {
                $attachment_alts[$attachment_id] = $alt;
            }
            $image['alt'] = $alt;
            $settings['image'] = $image;
            $changed = true;
        }
        if ($href !== $current['href']) {
            if ($href === '') {
                $settings['link_to'] = 'none';
            } else {
                $settings['link_to'] = 'custom';
                $settings['link'] = $this->with_link_url($settings['link'] ?? null, $href);
            }
            $changed = true;
        }

        return $changed ? $settings : null;
    }

    /**
     * Rendered state of an image widget: the src Elementor prints (the
     * attachment at the widget's size), its alt (the attachment's alt text
     * for a Media Library image) and its link target.
     *
     * @param array<string, mixed> $settings
     * @return array{src: string, alt: string, href: string}
     */
    private function image_state(array $settings): array
    {
        $image = $settings['image'];
        $attachment_id = isset($image['id']) && is_numeric($image['id']) ? (int) $image['id'] : 0;
        $src = (string) $image['url'];
        $alt = (string) ($image['alt'] ?? '');
        if ($attachment_id > 0) {
            $size = isset($settings['image_size']) && is_string($settings['image_size']) && $settings['image_size'] !== '' ? $settings['image_size'] : 'large';
            $sized = $size !== 'custom' ? wp_get_attachment_image_url($attachment_id, $size) : false;
            if (is_string($sized) && $sized !== '') {
                $src = $sized;
            }
            $alt = (string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
        }
        $link_to = isset($settings['link_to']) && is_string($settings['link_to']) ? $settings['link_to'] : 'none';
        $href = '';
        if ($link_to === 'custom') {
            $href = $this->link_url($settings['link'] ?? null);
        } elseif ($link_to === 'file') {
            $href = (string) $image['url'];
        }

        return ['src' => $src, 'alt' => $alt, 'href' => $href];
    }

    /**
     * @param array<mixed>                        $elements
     * @param array<string, array<string, mixed>> $updates Settings keyed by element id.
     * @return array<mixed>
     */
    private function replace_settings(array $elements, array $updates): array
    {
        foreach ($elements as $index => $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = isset($node['id']) && is_string($node['id']) ? $node['id'] : '';
            if (($node['elType'] ?? '') === 'widget' && isset($updates[$id])) {
                $elements[$index]['settings'] = $updates[$id];
                continue;
            }
            if (isset($node['elements']) && is_array($node['elements'])) {
                $elements[$index]['elements'] = $this->replace_settings($node['elements'], $updates);
            }
        }

        return $elements;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function heading_tag(array $settings): string
    {
        $size = $settings['header_size'] ?? 'h2';

        return is_string($size) && $size !== '' ? strtolower($size) : 'h2';
    }

    /**
     * @param mixed $link
     */
    private function link_url($link): string
    {
        return is_array($link) && isset($link['url']) && is_string($link['url']) ? trim($link['url']) : '';
    }

    /**
     * @param mixed $link
     * @return array<string, mixed>
     */
    private function with_link_url($link, string $url): array
    {
        $link = is_array($link) ? $link : [];
        $link['url'] = $url;

        return $link;
    }

    private function attr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function attr_value(string $attributes, string $name): string
    {
        if (preg_match('/(?:^|\s)' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attributes, $match) !== 1) {
            return '';
        }
        $raw = $match[3] ?? '';
        if (($match[2] ?? '') !== '') {
            $raw = $match[2];
        }
        if ($match[1] !== '') {
            $raw = $match[1];
        }

        return html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function mismatch(string $message): \WP_Error
    {
        return new \WP_Error(self::ERROR_WIDGET_MISMATCH, $message, ['status' => 422]);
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
