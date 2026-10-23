<?php
/**
 * Single-article read and partial patch for Sorank audit fixes (plugin 2.3.0).
 *
 * read() returns everything Sorank needs to snapshot and restore a post:
 * title, body, slug, excerpt, SEO fields, featured image, Elementor state,
 * stored JSON-LD, a revision identifier and a body content hash.
 *
 * Elementor (plugin 2.4.0): a Sorank-shaped document exposes its single
 * text widget; a layout built in the Elementor editor exposes its static
 * text-editor, heading and image widgets as marked segments
 * (Sorank_Elementor_Data::compose_widget_html()) that a body patch maps back
 * onto those widgets, leaving every other widget untouched.
 *
 * patch() touches only the keys present in the payload. Every validation
 * (payload shape, optimistic revision check, Elementor body guard, featured
 * image reference) runs before the first write so a refused patch never
 * leaves a partial change behind.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Article_Editor
{
    public const ERROR_SOURCE_CHANGED = 'source_changed';
    public const ERROR_ELEMENTOR_LOCKED = 'elementor_content_locked';

    /** Keys accepted under `seo` in a patch payload. */
    private const SEO_TEXT_FIELDS = ['title', 'description', 'focus_keyword', 'canonical'];

    private Sorank_Publisher $publisher;
    private Sorank_Elementor_Data $elementor_data;
    private Sorank_Seo_Meta $seo_meta;

    public function __construct(Sorank_Publisher $publisher, ?Sorank_Elementor_Data $elementor_data = null, ?Sorank_Seo_Meta $seo_meta = null)
    {
        $this->publisher = $publisher;
        $this->elementor_data = $elementor_data ?? new Sorank_Elementor_Data();
        $this->seo_meta = $seo_meta ?? new Sorank_Seo_Meta();
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    public function read(int $post_id)
    {
        $post = $this->load_post($post_id);
        if (is_wp_error($post)) {
            return $post;
        }

        return $this->describe($post);
    }

    /**
     * @param array<string, mixed> $params Decoded JSON payload from POST /sorank/v1/articles/patch.
     * @return array<string, mixed>|\WP_Error
     */
    public function patch(array $params)
    {
        $post_id = isset($params['post_id']) && is_int($params['post_id']) ? $params['post_id'] : 0;
        $post = $this->load_post($post_id);
        if (is_wp_error($post)) {
            return $post;
        }

        $changes = $this->validate_patch($params);
        if (is_wp_error($changes)) {
            return $changes;
        }

        $current = $this->describe($post);
        $if_revision = $params['if_revision'] ?? null;
        $if_hash = $params['if_content_hash'] ?? null;
        if ((is_string($if_revision) && $if_revision !== '' && $if_revision !== $current['revision']) ||
            (is_string($if_hash) && $if_hash !== '' && $if_hash !== $current['content_hash'])) {
            return new \WP_Error(
                self::ERROR_SOURCE_CHANGED,
                'The post changed since the provided revision.',
                [
                    'status' => 409,
                    'response' => [
                        'current_revision' => $current['revision'],
                        'current_content_hash' => $current['content_hash'],
                    ],
                ]
            );
        }

        $touches_body = array_key_exists('content_html', $changes);
        if ($touches_body && $current['body_locked']) {
            return new \WP_Error(
                self::ERROR_ELEMENTOR_LOCKED,
                'This post is built with Elementor; its body cannot be patched. Metadata patches are allowed.',
                ['status' => 422]
            );
        }

        // An Elementor editor layout is patched widget by widget. The mapping is
        // checked before any image I/O so a mismatched body writes nothing.
        $elementor_document = null;
        $widget_patch = null;
        if ($touches_body && $current['is_elementor']) {
            $state = $this->elementor_state((int) $post->ID);
            if ($state['simple_html'] === null && $state['document'] !== null) {
                $elementor_document = $state['document'];
                $widget_patch = $this->elementor_data->apply_widget_html($elementor_document, (string) $changes['content_html']);
                if (is_wp_error($widget_patch)) {
                    return $widget_patch;
                }
            }
        }

        // Image I/O happens before any post write so a failed download leaves the post untouched.
        $uploaded_inline = [];
        $featured_attachment = null;
        $needs_media = !empty($changes['inline_images']) ||
            (isset($changes['featured_image']['url']) && !isset($changes['featured_image']['attachment_id']));
        if ($needs_media) {
            $this->publisher->require_media_includes();
        }
        if ($touches_body) {
            foreach ($changes['inline_images'] ?? [] as $image) {
                $attachment_id = $this->publisher->sideload_image($image['supabase_url'], $image['alt']);
                if (is_wp_error($attachment_id)) {
                    return $attachment_id;
                }
                $wp_url = (string) wp_get_attachment_url((int) $attachment_id);
                if ($wp_url !== '') {
                    $changes['content_html'] = str_replace($image['supabase_url'], $wp_url, (string) $changes['content_html']);
                }
                $uploaded_inline[] = [
                    'supabase_url' => $image['supabase_url'],
                    'url' => $wp_url,
                    'attachment_id' => (int) $attachment_id,
                ];
            }
            if ($elementor_document !== null && $uploaded_inline !== []) {
                // Map again with the Media Library URLs of the sideloaded images.
                $widget_patch = $this->elementor_data->apply_widget_html($elementor_document, (string) $changes['content_html']);
                if (is_wp_error($widget_patch)) {
                    return $widget_patch;
                }
            }
        }
        if (array_key_exists('featured_image', $changes) && $changes['featured_image'] !== null) {
            $featured_attachment = $this->resolve_featured_attachment($changes['featured_image']);
            if (is_wp_error($featured_attachment)) {
                return $featured_attachment;
            }
        }

        $layout_json = null;
        if (is_array($widget_patch) && $widget_patch['changed']) {
            $encoded = wp_json_encode($widget_patch['document']);
            if (!is_string($encoded)) {
                return new \WP_Error('sorank_update_failed', 'WordPress could not save the Elementor layout.', ['status' => 500]);
            }
            $layout_json = $encoded;
        }

        // Metadata is written first and the post is saved once at the end, even
        // for metadata-only patches: the standard save hooks rebuild SEO plugin
        // caches (Yoast SEO indexables only refresh on post save) and move the
        // post revision so a later if_revision check sees this change. Only the
        // patched columns are sent; wp_update_post() re-saves the other stored
        // columns, which the REST controller keeps byte-identical when kses applies.
        $updated_fields = [];
        $post_fields = ['title' => 'post_title', 'content_html' => 'post_content', 'slug' => 'post_name', 'excerpt' => 'post_excerpt'];
        foreach (array_keys($post_fields) as $field) {
            if (array_key_exists($field, $changes)) {
                $updated_fields[] = $field;
            }
        }

        if (is_array($widget_patch)) {
            // Elementor renders from _elementor_data: post_content keeps Elementor's own copy.
            if ($layout_json !== null) {
                $this->publisher->write_elementor_layout((int) $post->ID, $layout_json);
            }
            foreach ($widget_patch['attachment_alts'] as $attachment_id => $alt) {
                update_post_meta((int) $attachment_id, '_wp_attachment_image_alt', wp_slash(sanitize_text_field((string) $alt)));
            }
        } elseif ($touches_body && $current['is_elementor']) {
            // A Sorank-shaped single-widget document is rebuilt from the patched body.
            $this->publisher->write_elementor_document((int) $post->ID, (string) $changes['content_html']);
        }

        if (array_key_exists('featured_image', $changes)) {
            if ($changes['featured_image'] === null) {
                delete_post_thumbnail((int) $post->ID);
            } else {
                if (is_int($featured_attachment) && $featured_attachment > 0) {
                    set_post_thumbnail((int) $post->ID, $featured_attachment);
                }
                $thumbnail_id = is_int($featured_attachment) && $featured_attachment > 0
                    ? $featured_attachment
                    : (int) get_post_thumbnail_id((int) $post->ID);
                if (array_key_exists('alt', $changes['featured_image']) && $thumbnail_id > 0) {
                    update_post_meta($thumbnail_id, '_wp_attachment_image_alt', wp_slash((string) $changes['featured_image']['alt']));
                }
            }
            $updated_fields[] = 'featured_image';
        }

        if (isset($changes['seo'])) {
            $this->seo_meta->write((int) $post->ID, $changes['seo']);
            foreach (array_keys($changes['seo']) as $seo_field) {
                $updated_fields[] = 'seo.' . $seo_field;
            }
        }

        if (array_key_exists('json_ld', $changes)) {
            $this->seo_meta->write_json_ld((int) $post->ID, $changes['json_ld']);
            $updated_fields[] = 'json_ld';
        }

        $postarr = ['ID' => (int) $post->ID];
        foreach ($post_fields as $field => $column) {
            if ($field === 'content_html' && is_array($widget_patch)) {
                continue;
            }
            if (array_key_exists($field, $changes)) {
                $postarr[$column] = wp_slash((string) $changes[$field]);
            }
        }
        $saved = wp_update_post($postarr, true);
        if (is_wp_error($saved) || !$saved) {
            return new \WP_Error('sorank_update_failed', 'WordPress could not save the article.', ['status' => 500]);
        }

        $fresh = $this->load_post((int) $post->ID);
        $result = is_wp_error($fresh) ? $current : $this->describe($fresh);
        $result['updated_fields'] = $updated_fields;
        $result['inline_images'] = $uploaded_inline;

        return $result;
    }

    /**
     * Validate and normalize a patch payload. Returns only the keys present.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|\WP_Error
     */
    private function validate_patch(array $params)
    {
        $changes = [];

        foreach (['if_revision', 'if_content_hash'] as $guard) {
            if (array_key_exists($guard, $params) && $params[$guard] !== null && !is_string($params[$guard])) {
                return $this->invalid($guard . ' must be a string.');
            }
        }

        if (array_key_exists('title', $params)) {
            if (!is_string($params['title']) || trim(wp_strip_all_tags($params['title'])) === '') {
                return $this->invalid('title must be a non-empty string.');
            }
            $changes['title'] = wp_strip_all_tags($params['title']);
        }
        if (array_key_exists('content_html', $params)) {
            if (!is_string($params['content_html']) || trim($params['content_html']) === '') {
                return $this->invalid('content_html must be a non-empty string.');
            }
            $changes['content_html'] = $params['content_html'];
        }
        if (array_key_exists('slug', $params)) {
            $slug = is_string($params['slug']) ? sanitize_title($params['slug']) : '';
            if ($slug === '') {
                return $this->invalid('slug must be a non-empty string.');
            }
            $changes['slug'] = $slug;
        }
        if (array_key_exists('excerpt', $params)) {
            if (!is_string($params['excerpt'])) {
                return $this->invalid('excerpt must be a string.');
            }
            $changes['excerpt'] = wp_strip_all_tags($params['excerpt']);
        }

        if (array_key_exists('inline_images', $params)) {
            if (!array_key_exists('content_html', $changes)) {
                return $this->invalid('inline_images requires content_html.');
            }
            if (!is_array($params['inline_images'])) {
                return $this->invalid('inline_images must be an array.');
            }
            $images = [];
            foreach ($params['inline_images'] as $image) {
                $url = is_array($image) && isset($image['supabase_url']) && is_string($image['supabase_url']) ? esc_url_raw($image['supabase_url']) : '';
                if ($url === '') {
                    return $this->invalid('Each inline image needs a valid supabase_url.');
                }
                $images[] = [
                    'supabase_url' => (string) $image['supabase_url'],
                    'alt' => isset($image['alt']) && is_string($image['alt']) ? sanitize_text_field($image['alt']) : '',
                ];
            }
            $changes['inline_images'] = $images;
        }

        if (array_key_exists('featured_image', $params)) {
            $featured = $this->validate_featured_image($params['featured_image']);
            if (is_wp_error($featured)) {
                return $featured;
            }
            $changes['featured_image'] = $featured;
        }

        if (array_key_exists('seo', $params)) {
            $seo = $this->validate_seo($params['seo']);
            if (is_wp_error($seo)) {
                return $seo;
            }
            if ($seo !== []) {
                $changes['seo'] = $seo;
            }
        }

        if (array_key_exists('json_ld', $params)) {
            if ($params['json_ld'] !== null && !$this->seo_meta->is_valid_json_ld($params['json_ld'])) {
                return $this->invalid('json_ld must be a JSON object (or a list of objects) under 64 KB, or null.');
            }
            $changes['json_ld'] = $params['json_ld'];
        }

        if ($changes === []) {
            return $this->invalid('The patch does not contain any field to update.');
        }

        return $changes;
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>|null|\WP_Error
     */
    private function validate_featured_image($value)
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            return $this->invalid('featured_image must be an object or null.');
        }
        $featured = [];
        if (array_key_exists('attachment_id', $value)) {
            if (!is_int($value['attachment_id']) || $value['attachment_id'] <= 0) {
                return $this->invalid('featured_image.attachment_id must be a positive integer.');
            }
            $featured['attachment_id'] = $value['attachment_id'];
        }
        if (array_key_exists('url', $value)) {
            $url = is_string($value['url']) ? esc_url_raw($value['url']) : '';
            if ($url === '') {
                return $this->invalid('featured_image.url must be a valid URL.');
            }
            $featured['url'] = $url;
        }
        if (array_key_exists('alt', $value)) {
            if (!is_string($value['alt'])) {
                return $this->invalid('featured_image.alt must be a string.');
            }
            $featured['alt'] = sanitize_text_field($value['alt']);
        }
        if ($featured === []) {
            return $this->invalid('featured_image needs attachment_id, url or alt.');
        }

        return $featured;
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>|\WP_Error
     */
    private function validate_seo($value)
    {
        if (!is_array($value)) {
            return $this->invalid('seo must be an object.');
        }
        $seo = [];
        foreach (self::SEO_TEXT_FIELDS as $field) {
            if (!array_key_exists($field, $value)) {
                continue;
            }
            if (!is_string($value[$field])) {
                return $this->invalid('seo.' . $field . ' must be a string.');
            }
            if ($field === 'canonical') {
                $canonical = trim($value[$field]);
                $sanitized = $canonical === '' ? '' : esc_url_raw($canonical, ['http', 'https']);
                if ($canonical !== '' && $sanitized === '') {
                    return $this->invalid('seo.canonical must be an http(s) URL or an empty string.');
                }
                $seo[$field] = $sanitized;
                continue;
            }
            $seo[$field] = Sorank_Seo_Meta::sanitize_text($value[$field]);
        }
        if (array_key_exists('noindex', $value)) {
            if (!is_bool($value['noindex'])) {
                return $this->invalid('seo.noindex must be a boolean.');
            }
            $seo['noindex'] = $value['noindex'];
        }

        return $seo;
    }

    /**
     * @param array<string, mixed> $featured
     * @return int|\WP_Error Attachment id, or 0 when only the alt text changes.
     */
    private function resolve_featured_attachment(array $featured)
    {
        if (isset($featured['attachment_id'])) {
            $attachment = get_post((int) $featured['attachment_id']);
            if (!($attachment instanceof \WP_Post) || $attachment->post_type !== 'attachment' || !wp_attachment_is_image((int) $attachment->ID)) {
                return new \WP_Error('sorank_invalid_featured_image', 'featured_image.attachment_id is not an image attachment.', ['status' => 400]);
            }

            return (int) $attachment->ID;
        }
        if (isset($featured['url'])) {
            $local = (int) attachment_url_to_postid((string) $featured['url']);
            if ($local > 0) {
                return $local;
            }

            return $this->publisher->sideload_image((string) $featured['url'], (string) ($featured['alt'] ?? ''));
        }

        return 0;
    }

    /**
     * @return \WP_Post|\WP_Error
     */
    private function load_post(int $post_id)
    {
        if ($post_id <= 0) {
            return $this->invalid('A valid post_id is required.');
        }
        $post = get_post($post_id);
        if (!($post instanceof \WP_Post) || $post->post_type !== 'post' || $post->post_status === 'trash') {
            return new \WP_Error('sorank_not_found', 'No post matches this id.', ['status' => 404]);
        }

        return $post;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(\WP_Post $post): array
    {
        $post_id = (int) $post->ID;
        $elementor = $this->elementor_state($post_id);
        $content_html = $elementor['simple_html'] ?? $elementor['widget_html'] ?? (string) $post->post_content;
        $body_locked = $elementor['managed'] && $elementor['simple_html'] === null && $elementor['widget_html'] === null;

        $thumbnail_id = (int) get_post_thumbnail_id($post_id);
        $featured = null;
        if ($thumbnail_id > 0) {
            $url = wp_get_attachment_url($thumbnail_id);
            $featured = [
                'attachment_id' => $thumbnail_id,
                'url' => is_string($url) ? $url : '',
                'alt' => (string) get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true),
            ];
        }

        $revisions = wp_get_post_revisions($post_id, ['posts_per_page' => 1, 'fields' => 'ids']);
        $latest_revision = is_array($revisions) && !empty($revisions) ? (int) reset($revisions) : null;

        $seo = $this->seo_meta->read($post_id);

        return [
            'post_id' => $post_id,
            'slug' => (string) $post->post_name,
            'status' => (string) $post->post_status,
            'link' => (string) get_permalink($post_id),
            'title' => (string) $post->post_title,
            'content_html' => $content_html,
            'excerpt' => (string) $post->post_excerpt,
            'content_hash' => hash('sha256', $content_html),
            'revision' => (string) $post->post_modified_gmt,
            'latest_revision_id' => $latest_revision,
            'modified_gmt' => (string) get_post_modified_time('c', true, $post),
            'seo' => $seo,
            // Same source as GET /articles: seo.description is the SEO field
            // itself, and an excerpt_fallback source tells Sorank that the
            // rendered head settles the live description.
            'meta_description_source' => Sorank_Seo_Meta::description_source($seo),
            'featured_image' => $featured,
            'is_elementor' => $elementor['managed'],
            'body_locked' => $body_locked,
            // Plugin 2.4.0: the body of this Elementor-managed post can be patched.
            'elementor_patchable' => $elementor['managed'] && !$body_locked,
            'json_ld' => $this->seo_meta->read_json_ld($post_id),
            'json_ld_output' => $this->seo_meta->seo_plugin_outputs_article_schema() ? 'seo_plugin' : 'sorank',
        ];
    }

    /**
     * Elementor state of a post. `simple_html` carries the widget HTML when the
     * document is Sorank-shaped (one section, one column, one text-editor widget
     * without extra settings) and can be rebuilt losslessly from HTML. Otherwise
     * `widget_html` carries the marked segments of its patchable widgets, or
     * null when none can be patched (the body is then locked).
     *
     * @return array{managed: bool, simple_html: string|null, widget_html: string|null, document: array<mixed>|null}
     */
    private function elementor_state(int $post_id): array
    {
        $mode = (string) get_post_meta($post_id, '_elementor_edit_mode', true);
        $raw = get_post_meta($post_id, '_elementor_data', true);
        if ($mode !== 'builder' || !is_string($raw) || $raw === '' || $raw === '[]') {
            return ['managed' => false, 'simple_html' => null, 'widget_html' => null, 'document' => null];
        }

        $document = json_decode($raw, true);
        if (!is_array($document)) {
            return ['managed' => true, 'simple_html' => null, 'widget_html' => null, 'document' => null];
        }
        $simple_html = $this->simple_document_html($document);

        return [
            'managed' => true,
            'simple_html' => $simple_html,
            'widget_html' => $simple_html === null ? $this->elementor_data->compose_widget_html($document) : null,
            'document' => $document,
        ];
    }

    /**
     * @param array<mixed> $document
     */
    private function simple_document_html(array $document): ?string
    {
        $section = $this->single_child($document, 'section', ['structure']);
        $column = $section !== null ? $this->single_child($section['elements'] ?? null, 'column', ['_column_size', '_inline_size']) : null;
        $widget = $column !== null ? $this->single_child($column['elements'] ?? null, 'widget', ['editor']) : null;
        if ($widget === null || ($widget['widgetType'] ?? '') !== 'text-editor' || !empty($widget['elements'])) {
            return null;
        }
        $html = $widget['settings']['editor'] ?? null;

        return is_string($html) ? $html : null;
    }

    /**
     * @param mixed         $elements
     * @param array<string> $allowed_settings
     * @return array<string, mixed>|null
     */
    private function single_child($elements, string $type, array $allowed_settings): ?array
    {
        if (!is_array($elements) || count($elements) !== 1) {
            return null;
        }
        $node = reset($elements);
        if (!is_array($node) || ($node['elType'] ?? '') !== $type) {
            return null;
        }
        $settings = $node['settings'] ?? [];
        if (!is_array($settings) || array_diff(array_keys($settings), $allowed_settings) !== []) {
            return null;
        }

        return $node;
    }

    private function invalid(string $message): \WP_Error
    {
        return new \WP_Error('sorank_invalid_payload', $message, ['status' => 400]);
    }
}
