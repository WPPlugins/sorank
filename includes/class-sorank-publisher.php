<?php
/**
 * Orchestrates article publishing: slug check, image sideload, post creation,
 * SEO meta injection and Elementor compatibility.
 *
 * The whole flow runs inside a single Sorank → plugin request. The plugin
 * pulls images from Supabase (or any public URL) via wp_remote_get, uploads
 * them to the Media Library with media_handle_sideload, rewrites the HTML,
 * then saves the post and its SEO fields (Sorank_Seo_Meta). Source-keyed
 * requests reserve a draft before image I/O.
 *
 * Generating the thumbnails of several large images can outlast a host's PHP
 * time limit (often 30 seconds), which WordPress reports as a "critical
 * error": each heavy step extends it (plugin 2.6.3). Images keep their source
 * article and content hash, so a retry or an update reuses the copy already
 * in the Media Library instead of uploading it again, and the unused copies
 * earlier attempts left behind are removed in the background
 * (Sorank_Media_Cleanup).
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Publisher
{
    private Sorank_Elementor_Data $elementor_data;
    private ?Sorank_Publication_Registry $publication_registry;
    private Sorank_Seo_Meta $seo_meta;
    private Sorank_Polylang $polylang;
    private Sorank_Media_Cleanup $media_cleanup;

    /** Seconds of PHP execution time granted to each heavy step of a write. */
    public const STEP_TIME_LIMIT = 120;

    /** Marker of the one-time repair of posts rendered from a Sorank-generated document. */
    public const OPTION_LAYOUT_REPAIR = 'sorank_generated_layout_repair';
    /** Posts the running repair already checked and kept (their layout was not generated). */
    public const OPTION_LAYOUT_REPAIR_OFFSET = 'sorank_generated_layout_repair_offset';
    private const LAYOUT_REPAIR_VERSION = '1';
    private const LAYOUT_REPAIR_BATCH = 100;

    /**
     * Address an attachment was imported from, so a later write of the same
     * post (an update, a retry after a failed attempt) reuses it. Recorded
     * before the thumbnails are generated since 2.6.4.
     */
    public const META_SOURCE_URL = '_sorank_source_url';

    /** post_author of the posts and attachments a write creates; null keeps WordPress's default. */
    private ?int $author_id = null;

    public function __construct(?Sorank_Elementor_Data $elementor_data = null, ?Sorank_Publication_Registry $publication_registry = null, ?Sorank_Seo_Meta $seo_meta = null, ?Sorank_Polylang $polylang = null, ?Sorank_Media_Cleanup $media_cleanup = null)
    {
        $this->elementor_data = $elementor_data ?? new Sorank_Elementor_Data();
        $this->publication_registry = $publication_registry;
        $this->seo_meta = $seo_meta ?? new Sorank_Seo_Meta();
        $this->polylang = $polylang ?? new Sorank_Polylang();
        $this->media_cleanup = $media_cleanup ?? new Sorank_Media_Cleanup();
    }

    /**
     * Run $write with an explicit post_author for the posts and attachments it
     * creates. Updates keep the stored author.
     *
     * Token-authenticated writes run as the pairing administrator (for the
     * HTML filter only); passing the request's own user here keeps the
     * authorship of earlier versions, where WordPress assigned the user of the
     * REST request (none for a bearer token) instead of that administrator.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    public function with_author(int $author_id, callable $write)
    {
        $previous = $this->author_id;
        $this->author_id = max(0, $author_id);
        try {
            return $write();
        } finally {
            $this->author_id = $previous;
        }
    }

    /**
     * Add the explicit author, when one is set, to a post or attachment insert.
     *
     * @param array<string, mixed> $postarr
     * @return array<string, mixed>
     */
    private function with_post_author(array $postarr): array
    {
        if ($this->author_id !== null) {
            $postarr['post_author'] = $this->author_id;
        }

        return $postarr;
    }

    /**
     * @param array<string, mixed> $params Decoded JSON payload from POST /sorank/v1/articles.
     * @return array{post_id: int, post_url: string, featured_image_url: string|null}|\WP_Error
     */
    public function publish(array $params)
    {
        $title = isset($params['title']) ? (string) $params['title'] : '';
        $content_html = isset($params['content_html']) ? (string) $params['content_html'] : '';
        $content_blocks = isset($params['content_blocks']) ? (string) $params['content_blocks'] : '';
        $slug = isset($params['slug']) ? sanitize_title((string) $params['slug']) : '';
        $excerpt = isset($params['excerpt']) ? (string) $params['excerpt'] : '';
        $category_id = isset($params['category_id']) ? (int) $params['category_id'] : 0;
        $seo_meta = isset($params['seo_meta']) && is_array($params['seo_meta']) ? $params['seo_meta'] : [];
        $featured = isset($params['featured_image']) && is_array($params['featured_image']) ? $params['featured_image'] : null;
        $inline_images = isset($params['inline_images']) && is_array($params['inline_images']) ? $params['inline_images'] : [];
        $status = $this->resolve_status(isset($params['status']) ? (string) $params['status'] : 'publish');
        $article_id = isset($params['article_id']) ? strtolower(trim((string) $params['article_id'])) : '';
        // Article language (BCP 47, plugin 2.6.2). With Polylang it files the
        // post under that language instead of the site's default one.
        $language = $this->polylang->resolve_language(isset($params['language']) ? (string) $params['language'] : '') ?? '';

        if ($title === '' || $content_html === '' || $slug === '') {
            return new \WP_Error(
                'sorank_invalid_payload',
                'Title, content_html and slug are required.',
                ['status' => 400]
            );
        }

        if ($category_id > 0 && !term_exists($category_id, 'category')) {
            return new \WP_Error(
                'sorank_category_not_found',
                'The requested category does not exist on this site.',
                ['status' => 400]
            );
        }
        // An article language missing on the site leaves the post in the
        // default language: its category must be in that language too.
        $category_id = $this->polylang->category_for_language($category_id, $language !== '' ? $language : $this->polylang->default_language());

        if ($article_id !== '' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $article_id)) {
            return new \WP_Error('sorank_invalid_article_id', 'Article ID must be a UUID.', ['status' => 400]);
        }

        $registry = null;
        $claim_token = null;
        $post_id = 0;
        $reserved_status = 'draft';
        try {
        if ($article_id !== '') {
            $registry = $this->publication_registry ?? new Sorank_Publication_Registry();
            $claim = $registry->claim($article_id);
            if (is_wp_error($claim)) {
                return $claim;
            }
            $claim_token = $claim['token'];
            $existing_id = (int) $claim['post_id'];
            if ($existing_id === 0 && !$claim['completed']) {
                $matches = get_posts([
                    'post_type' => 'post',
                    'post_status' => ['draft', 'pending', 'private', 'publish', 'future', 'trash'],
                    'numberposts' => 1,
                    'fields' => 'ids',
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Crash recovery only; indexed meta_key narrows the search.
                    'meta_query' => [[
                        'key' => '_sorank_source_article_id',
                        'value' => $article_id,
                        'compare' => '=',
                    ]],
                ]);
                if (!empty($matches)) {
                    $existing_id = (int) $matches[0];
                    if (!$registry->record_post($article_id, $claim_token, $existing_id)) {
                        $registry->fail($article_id, $claim_token);
                        return new \WP_Error('sorank_publication_registry_error', 'Publication state is unavailable.', ['status' => 503]);
                    }
                }
            }
            if ($existing_id > 0 || $claim['completed']) {
                $post = $existing_id > 0 ? get_post($existing_id) : null;
                $pending = $post && get_post_meta($existing_id, '_sorank_publication_pending', true) === '1';
                if (!$post || get_post_meta($existing_id, '_sorank_source_article_id', true) !== $article_id ||
                    (! $pending && (string) $post->post_status !== $status) ||
                    ($pending && !in_array((string) $post->post_status, ['draft', $status], true))) {
                    return new \WP_Error('sorank_existing_post_conflict', 'Existing article needs manual review.', ['status' => 409]);
                }
                if ($claim['completed'] && $pending) {
                    return new \WP_Error('sorank_publication_registry_error', 'Publication state is unavailable.', ['status' => 503]);
                }
                if (!$pending) {
                    if ($claim_token !== null && !$registry->complete($article_id, $claim_token, $existing_id)) {
                        return new \WP_Error('sorank_publication_registry_error', 'Publication state is unavailable.', ['status' => 503]);
                    }
                    $claim_token = null;
                    return [
                        'post_id' => $existing_id,
                        'post_url' => (string) get_permalink($existing_id),
                        'featured_image_url' => null,
                    ];
                }
                $post_id = $existing_id;
                $reserved_status = (string) $post->post_status;
            }
        }

        if ($post_id === 0 && get_page_by_path($slug, OBJECT, 'post')) {
            return new \WP_Error(
                'sorank_slug_exists',
                'A post with this slug already exists.',
                ['status' => 409]
            );
        }

        // Reserve the source identity before any remote image download. A
        // timeout or crashed-claim takeover can then only resume this draft.
        if ($article_id !== '' && $post_id === 0) {
            if (!$registry->owns_claim($article_id, $claim_token)) {
                return new \WP_Error('sorank_publish_in_progress', 'Publication ownership changed.', ['status' => 503]);
            }
            $placeholder = [
                'post_type' => 'post',
                'post_title' => wp_strip_all_tags($title),
                'post_content' => $this->post_body($content_html, $content_blocks),
                'post_excerpt' => wp_strip_all_tags($excerpt),
                'post_status' => 'draft',
                'post_name' => $slug,
                'meta_input' => [
                    '_sorank_source_article_id' => $article_id,
                    '_sorank_publication_pending' => '1',
                ],
            ];
            if ($category_id > 0) {
                $placeholder['post_category'] = [$category_id];
            }
            $reserved = wp_insert_post($this->with_post_author($placeholder), true);
            if (is_wp_error($reserved) || !$reserved) {
                return new \WP_Error('sorank_insert_failed', 'WordPress could not reserve the article.', ['status' => 500]);
            }
            $post_id = (int) $reserved;
            if (!$registry->record_post($article_id, $claim_token, $post_id)) {
                return new \WP_Error('sorank_publication_registry_error', 'Publication state is unavailable.', ['status' => 503]);
            }
        }

        $this->require_media_includes();

        // 1. Featured image (optional).
        $featured_id = null;
        $used_images = [];
        if ($featured !== null && !empty($featured['supabase_url'])) {
            $featured_id = $this->sideload_image(
                (string) $featured['supabase_url'],
                (string) ($featured['alt'] ?? ''),
                (string) ($featured['caption'] ?? ''),
                $post_id
            );
            if (is_wp_error($featured_id)) {
                return $featured_id;
            }
            $used_images[] = (int) $featured_id;
        }

        // 2. Inline images (optional).
        foreach ($inline_images as $image) {
            if (!is_array($image) || empty($image['supabase_url'])) {
                continue;
            }
            $attachment_id = $this->sideload_image(
                (string) $image['supabase_url'],
                (string) ($image['alt'] ?? ''),
                (string) ($image['caption'] ?? ''),
                $post_id
            );
            if (is_wp_error($attachment_id)) {
                return $attachment_id;
            }
            $used_images[] = (int) $attachment_id;
            $wp_url = wp_get_attachment_url($attachment_id);
            if (is_string($wp_url) && $wp_url !== '') {
                $content_html = str_replace((string) $image['supabase_url'], $wp_url, $content_html);
                $content_blocks = str_replace((string) $image['supabase_url'], $wp_url, $content_blocks);
            }
        }

        // The reserved draft took Polylang's default language when it was
        // inserted: file it under the article language before the final save
        // writes its category, so Polylang keeps that category as sent.
        if ($post_id > 0) {
            $this->polylang->set_post_language((int) $post_id, $language);
        }

        // 3. Finish the reserved draft, or use the legacy single-insert path.
        // Saving runs the hooks of the site's other plugins (SEO, cache):
        // give them a full step after the image processing.
        $this->extend_time_limit();
        $postarr = [
            'post_type' => 'post',
            'post_title' => wp_strip_all_tags($title),
            'post_content' => $this->post_body($content_html, $content_blocks),
            'post_excerpt' => wp_strip_all_tags($excerpt),
            'post_status' => $article_id !== '' ? $reserved_status : $status,
            'post_name' => $slug,
        ];
        if ($article_id !== '') {
            $postarr['meta_input'] = ['_sorank_source_article_id' => $article_id];
        }
        if ($category_id > 0) {
            $postarr['post_category'] = [$category_id];
        }

        if ($article_id !== '') {
            if (!$registry->owns_claim($article_id, $claim_token)) {
                return new \WP_Error('sorank_publish_in_progress', 'Publication ownership changed.', ['status' => 503]);
            }
            $postarr['ID'] = $post_id;
            unset($postarr['post_name']);
            $saved = wp_update_post($postarr, true);
        } else {
            $saved = wp_insert_post($this->with_post_author($postarr), true);
            $post_id = is_wp_error($saved) ? 0 : (int) $saved;
            $this->polylang->set_post_language((int) $post_id, $language);
        }

        if (is_wp_error($saved) || !$saved) {
            return new \WP_Error(
                'sorank_insert_failed',
                'WordPress could not save the article.',
                ['status' => 500]
            );
        }
        $this->seo_meta->write((int) $post_id, $this->seo_fields($seo_meta));

        // 4. Attach featured image.
        if ($featured_id !== null) {
            if ($claim_token !== null && !$registry->owns_claim($article_id, $claim_token)) {
                return new \WP_Error('sorank_publish_in_progress', 'Publication ownership changed.', ['status' => 503]);
            }
            set_post_thumbnail((int) $post_id, (int) $featured_id);
        }

        // 5. SEO meta + Elementor compatibility.
        if ($claim_token !== null && !$registry->owns_claim($article_id, $claim_token)) {
            return new \WP_Error('sorank_publish_in_progress', 'Publication ownership changed.', ['status' => 503]);
        }
        $this->apply_elementor_compat((int) $post_id, $content_html);

        if ($claim_token !== null) {
            if (!$registry->owns_claim($article_id, $claim_token)) {
                return new \WP_Error('sorank_publish_in_progress', 'Publication ownership changed.', ['status' => 503]);
            }
            if ($reserved_status !== $status) {
                $published = wp_update_post(['ID' => $post_id, 'post_status' => $status], true);
                if (is_wp_error($published) || !$published) {
                    return new \WP_Error('sorank_insert_failed', 'WordPress could not publish the article.', ['status' => 500]);
                }
            }
            if (!$registry->owns_claim($article_id, $claim_token)) {
                return new \WP_Error('sorank_publish_in_progress', 'Publication ownership changed.', ['status' => 503]);
            }
            if (!delete_post_meta($post_id, '_sorank_publication_pending')) {
                return new \WP_Error('sorank_publication_registry_error', 'Publication state is unavailable.', ['status' => 503]);
            }
            if (!$registry->complete($article_id, $claim_token, (int) $post_id)) {
                return new \WP_Error('sorank_publication_registry_error', 'Publication state is unavailable.', ['status' => 503]);
            }
            $claim_token = null;
        }
        $this->remove_unused_image_copies($used_images);

        return [
            'post_id' => (int) $post_id,
            'post_url' => (string) get_permalink((int) $post_id),
            'featured_image_url' => $featured_id !== null ? (string) wp_get_attachment_url((int) $featured_id) : null,
        ];
        } catch (\Throwable $error) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Production diagnostic with article ID, post ID and exception type only.
            error_log(sprintf(
                'Sorank publish exception article_id=%s post_id=%d type=%s',
                $article_id,
                (int) $post_id,
                get_class($error)
            ));
            return new \WP_Error('sorank_publish_failed', 'WordPress could not finish the article.', ['status' => 500]);
        } finally {
            if ($claim_token !== null && $registry !== null) {
                $registry->fail($article_id, $claim_token);
            }
        }
    }

    /**
     * Update an already-published (or drafted) post in place via wp_update_post.
     *
     * Mirrors publish() but targets an existing post id rather than inserting a
     * new one: it re-sideloads any new Supabase images, rewrites the in-body
     * URLs, refreshes the SEO fields (Yoast, Rank Math, native), Elementor data, the featured image,
     * category and slug, and honors the requested status. Sorank is the source
     * of truth for managed articles, so this overwrites the WordPress-side copy.
     *
     * The slug is NOT bounced for collisions here: the payload carries the
     * article's slug (the post's own, or a new one Sorank checked for conflicts,
     * such as the year-less slug of an audit rewrite). WordPress excludes the
     * post itself from the uniqueness check, so re-saving the same slug is a
     * no-op, and renaming a published post keeps the old slug in _wp_old_slug,
     * which WordPress core redirects to the new URL.
     *
     * `force_elementor_document: true` (plugin 2.4.0) rewrites the post's
     * Elementor layout with the Sorank document even when the Theme Builder
     * compatibility option is on, for an audit rewrite that replaces a layout
     * built in the Elementor editor.
     *
     * @param int                  $post_id Target post id (must be an existing post).
     * @param array<string, mixed> $params  Decoded JSON payload from POST /sorank/v1/articles/update.
     * @return array{post_id: int, post_url: string, featured_image_url: string|null, is_elementor: bool}|\WP_Error
     */
    public function update(int $post_id, array $params)
    {
        if ($post_id <= 0) {
            return new \WP_Error('sorank_invalid_payload', 'A valid post_id is required.', ['status' => 400]);
        }

        $existing = get_post($post_id);
        if (!($existing instanceof \WP_Post) || $existing->post_type !== 'post') {
            return new \WP_Error('sorank_not_found', 'No post matches this id.', ['status' => 404]);
        }

        $title = isset($params['title']) ? (string) $params['title'] : '';
        $content_html = isset($params['content_html']) ? (string) $params['content_html'] : '';
        $content_blocks = isset($params['content_blocks']) ? (string) $params['content_blocks'] : '';
        $slug = isset($params['slug']) ? sanitize_title((string) $params['slug']) : '';
        $excerpt = isset($params['excerpt']) ? (string) $params['excerpt'] : '';
        $category_id = isset($params['category_id']) ? (int) $params['category_id'] : 0;
        $seo_meta = isset($params['seo_meta']) && is_array($params['seo_meta']) ? $params['seo_meta'] : [];
        $featured = isset($params['featured_image']) && is_array($params['featured_image']) ? $params['featured_image'] : null;
        $inline_images = isset($params['inline_images']) && is_array($params['inline_images']) ? $params['inline_images'] : [];
        $status = $this->resolve_status(isset($params['status']) ? (string) $params['status'] : 'publish');

        if ($title === '' || $content_html === '') {
            return new \WP_Error('sorank_invalid_payload', 'Title and content_html are required.', ['status' => 400]);
        }
        if (array_key_exists('force_elementor_document', $params) && !is_bool($params['force_elementor_document'])) {
            return new \WP_Error('sorank_invalid_payload', 'force_elementor_document must be a boolean.', ['status' => 400]);
        }
        $force_elementor_document = ($params['force_elementor_document'] ?? false) === true;
        $language = $this->polylang->resolve_language(isset($params['language']) ? (string) $params['language'] : '') ?? '';
        $article_id = isset($params['article_id']) ? strtolower(trim((string) $params['article_id'])) : '';
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $article_id)) {
            // Images are only reused within one identified article.
            $article_id = '';
        }

        if ($category_id > 0 && !term_exists($category_id, 'category')) {
            return new \WP_Error('sorank_category_not_found', 'The requested category does not exist on this site.', ['status' => 400]);
        }

        $this->require_media_includes();

        // 1. Featured image (optional): the current cover, reused when unchanged.
        $featured_id = null;
        $used_images = [];
        if ($featured !== null && !empty($featured['supabase_url'])) {
            $featured_id = $this->sideload_image(
                (string) $featured['supabase_url'],
                (string) ($featured['alt'] ?? ''),
                (string) ($featured['caption'] ?? ''),
                $post_id
            );
            if (is_wp_error($featured_id)) {
                return $featured_id;
            }
            $used_images[] = (int) $featured_id;
        }

        // 2. Inline images (optional): sideload new Supabase URLs, rewrite body.
        foreach ($inline_images as $image) {
            if (!is_array($image) || empty($image['supabase_url'])) {
                continue;
            }
            $attachment_id = $this->sideload_image(
                (string) $image['supabase_url'],
                (string) ($image['alt'] ?? ''),
                (string) ($image['caption'] ?? ''),
                $post_id
            );
            if (is_wp_error($attachment_id)) {
                return $attachment_id;
            }
            $used_images[] = (int) $attachment_id;
            $wp_url = wp_get_attachment_url($attachment_id);
            if (is_string($wp_url) && $wp_url !== '') {
                $content_html = str_replace((string) $image['supabase_url'], $wp_url, $content_html);
                $content_blocks = str_replace((string) $image['supabase_url'], $wp_url, $content_blocks);
            }
        }

        // 3. Update the post in place, in the article language unless the post
        // already belongs to a translation group, with the category of its language.
        $this->extend_time_limit();
        $this->polylang->set_post_language($post_id, $language, true);
        $category_id = $this->polylang->category_for_language($category_id, $this->polylang->post_language($post_id));
        $postarr = [
            'ID' => $post_id,
            'post_title' => wp_strip_all_tags($title),
            'post_content' => $this->post_body($content_html, $content_blocks),
            'post_excerpt' => wp_strip_all_tags($excerpt),
            'post_status' => $status,
        ];
        if ($slug !== '') {
            $postarr['post_name'] = $slug;
        }
        if ($category_id > 0) {
            $postarr['post_category'] = [$category_id];
        }

        $updated = wp_update_post($postarr, true);
        if (is_wp_error($updated)) {
            return new \WP_Error('sorank_update_failed', $updated->get_error_message(), ['status' => 500]);
        }
        $this->seo_meta->write($post_id, $this->seo_fields($seo_meta));

        // 4. Attach featured image.
        if ($featured_id !== null) {
            set_post_thumbnail($post_id, (int) $featured_id);
        }

        // 5. Elementor compatibility (same shape as the create path). Report back whether
        // the post is Elementor-managed so Sorank can gate exchange placements on hosts
        // whose plugin is too old to render a retroactive edit under Elementor.
        $is_elementor = $this->apply_elementor_compat($post_id, $content_html, $force_elementor_document);
        $this->remove_unused_image_copies($used_images);

        return [
            'post_id' => $post_id,
            'post_url' => (string) get_permalink($post_id),
            'featured_image_url' => $featured_id !== null ? (string) wp_get_attachment_url((int) $featured_id) : null,
            'is_elementor' => $is_elementor,
        ];
    }

    /**
     * Flip a post between published and draft without touching its content,
     * reusing the same post id (no duplicate post/URL). Used by the unpublish
     * and re-publish flows.
     *
     * @return array{post_id: int, post_url: string, status: string}|\WP_Error
     */
    public function set_status(int $post_id, string $status)
    {
        if ($post_id <= 0) {
            return new \WP_Error('sorank_invalid_payload', 'A valid post_id is required.', ['status' => 400]);
        }

        $resolved = $this->resolve_status($status);

        $existing = get_post($post_id);
        if (!($existing instanceof \WP_Post) || $existing->post_type !== 'post') {
            return new \WP_Error('sorank_not_found', 'No post matches this id.', ['status' => 404]);
        }

        $updated = wp_update_post(['ID' => $post_id, 'post_status' => $resolved], true);
        if (is_wp_error($updated)) {
            return new \WP_Error('sorank_update_failed', $updated->get_error_message(), ['status' => 500]);
        }

        return [
            'post_id' => $post_id,
            'post_url' => (string) get_permalink($post_id),
            'status' => $resolved,
        ];
    }

    /**
     * Normalize the requested post status to the two values Sorank manages.
     * Anything other than an explicit "draft" maps to "publish" so an unknown
     * or empty value defaults to the historical auto-publish behavior.
     */
    protected function resolve_status(string $status): string
    {
        return $status === 'draft' ? 'draft' : 'publish';
    }

    /**
     * Body stored in post_content (plugin 2.6.0): the Gutenberg blocks when the
     * block editor edits posts, so the article opens as editable blocks rather
     * than one Classic block. The plain HTML is kept for the classic editor and
     * for posts Elementor renders from Sorank's generated document.
     */
    protected function post_body(string $content_html, string $content_blocks): string
    {
        if ($content_blocks === '' || strpos($content_blocks, '<!-- wp:') !== 0) {
            return $content_html;
        }
        if ($this->elementor_data->is_active() && !$this->elementor_data->theme_builder_compat()) {
            return $content_html;
        }
        if (!function_exists('use_block_editor_for_post_type') && defined('ABSPATH')) {
            $post_functions = ABSPATH . 'wp-admin/includes/post.php';
            if (is_readable($post_functions)) {
                require_once $post_functions;
            }
        }
        if (!function_exists('use_block_editor_for_post_type') || !use_block_editor_for_post_type('post')) {
            return $content_html;
        }

        // WordPress unslashes what it saves: the escapes of the block comments
        // must survive it.
        return wp_slash($content_blocks);
    }

    /**
     * Apply Sorank's Elementor compatibility to a post, identically for the
     * create and update paths.
     *
     * Two modes, depending on Sorank_Elementor_Data::theme_builder_compat()
     * (admin option, or an Elementor Pro Theme Builder "Single Post" template
     * detected on the site):
     *
     * - OFF: write a valid Elementor document so Elementor takes over
     *   rendering with proper theme integration (images, typography). Writing
     *   empty `[]` with edit_mode=builder would trigger an empty render and break
     *   the article. Suitable for sites that use Elementor without a "Single
     *   Post" Theme Builder template, where Sorank's auto-generated layout is the
     *   only thing styling the post.
     *
     * - ON (Theme Builder compat): keep the post as a plain WordPress post with
     *   raw HTML in post_content, so the site's single post layout (Theme
     *   Builder template through its display conditions, or the theme) renders
     *   it with its title, featured image and author. Setting
     *   `_elementor_edit_mode = builder` would put the post in Elementor's
     *   wp-post layout and silently bypass that layout. A document Sorank
     *   generated earlier is removed so the post renders as plain post again,
     *   and so is a forced layout (below), replaced by the plain post.
     *
     * In both cases we force `_wp_page_template = default` because Theme Builder
     * also bypasses posts whose page template is `elementor_canvas` or
     * `elementor_header_footer`.
     *
     * $force_document (update only) replaces a layout built in the Elementor
     * editor (`_elementor_edit_mode = builder`) with the Sorank article, also
     * while Elementor is inactive, so the previous layout never comes back.
     * Outside the compatibility mode the article becomes a Sorank document. A plain post (not built in Elementor) is left to
     * the mode: forcing it would set the builder mode and silently bypass the
     * site's Theme Builder template.
     */
    protected function apply_elementor_compat(int $post_id, string $content_html, bool $force_document = false): bool
    {
        $forced = $force_document &&
            (string) get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder';
        if (!$forced && !$this->elementor_data->is_active()) {
            return false;
        }

        $theme_builder_compat = $this->elementor_data->theme_builder_compat();

        if ($theme_builder_compat && ($forced || $this->elementor_data->post_generated_html($post_id) !== null)) {
            $this->remove_generated_document($post_id);
        } elseif ($forced || !$theme_builder_compat) {
            $this->write_elementor_document($post_id, $content_html);
        }

        update_post_meta($post_id, '_wp_page_template', 'default');

        return true;
    }

    /**
     * Body patch of a post rendered from a Sorank-generated document
     * (Sorank_Article_Editor): rebuild the document from the patched HTML, or
     * drop it in Theme Builder compatibility mode so the post renders as a
     * plain post from its patched post_content.
     */
    public function sync_generated_document(int $post_id, string $content_html): void
    {
        if ($this->elementor_data->theme_builder_compat()) {
            $this->remove_generated_document($post_id);
            return;
        }
        $this->write_elementor_document($post_id, $content_html);
    }

    /**
     * Once per site, when the Theme Builder compatibility mode applies: turn
     * every Sorank article still rendered from a Sorank-generated document
     * back into a plain post, so articles published before the mode applied
     * get the site's single post layout too. Runs on admin requests, one batch
     * per request, and again after the admin enables the option
     * (Sorank_Admin_Page clears the marker).
     */
    public function maybe_repair_generated_documents(): void
    {
        if (get_option(self::OPTION_LAYOUT_REPAIR) === self::LAYOUT_REPAIR_VERSION) {
            return;
        }
        if (!$this->elementor_data->is_active() || !$this->elementor_data->theme_builder_compat()) {
            return;
        }

        $batch = $this->repair_generated_documents((int) get_option(self::OPTION_LAYOUT_REPAIR_OFFSET, 0));
        if ($batch['done']) {
            update_option(self::OPTION_LAYOUT_REPAIR, self::LAYOUT_REPAIR_VERSION);
            delete_option(self::OPTION_LAYOUT_REPAIR_OFFSET);
            return;
        }
        update_option(self::OPTION_LAYOUT_REPAIR_OFFSET, $batch['next_offset'], false);
    }

    /**
     * Remove the Sorank-generated Elementor document of one batch of Sorank
     * articles (`_sorank_source_article_id`) rendered from one. Posts not
     * published by Sorank and layouts built in the Elementor editor are left
     * untouched. The post keeps its post_content, which every Sorank write
     * keeps in sync with the document. Repaired posts leave the builder query,
     * so $offset counts only the posts checked and kept.
     *
     * @return array{repaired: int, next_offset: int, done: bool}
     */
    public function repair_generated_documents(int $offset = 0): array
    {
        $post_ids = array_map('intval', (array) get_posts([
            'post_type' => 'post',
            'post_status' => 'any',
            'numberposts' => self::LAYOUT_REPAIR_BATCH,
            'offset' => max(0, $offset),
            'orderby' => 'ID',
            'order' => 'ASC',
            'fields' => 'ids',
            'no_found_rows' => true,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One-time repair, in batches.
            'meta_query' => [
                ['key' => '_elementor_edit_mode', 'value' => 'builder'],
                ['key' => '_sorank_source_article_id', 'compare' => 'EXISTS'],
            ],
        ]));
        if ($post_ids !== []) {
            update_meta_cache('post', $post_ids);
        }

        $repaired = 0;
        $kept = 0;
        foreach ($post_ids as $post_id) {
            if ($this->elementor_data->post_generated_html($post_id) === null) {
                $kept++;
                continue;
            }
            $this->remove_generated_document($post_id, false);
            $repaired++;
        }
        if ($repaired > 0) {
            $this->clear_elementor_files();
        }

        return [
            'repaired' => $repaired,
            'next_offset' => max(0, $offset) + $kept,
            'done' => count($post_ids) < self::LAYOUT_REPAIR_BATCH,
        ];
    }

    /**
     * Turn a post rendered from a Sorank-generated document back into a plain
     * post and purge its Elementor render caches.
     */
    private function remove_generated_document(int $post_id, bool $clear_files = true): void
    {
        delete_post_meta($post_id, '_elementor_edit_mode');
        delete_post_meta($post_id, '_elementor_data');
        delete_post_meta($post_id, '_elementor_version');
        delete_post_meta($post_id, '_elementor_template_type');
        $this->purge_elementor_cache($post_id, $clear_files);
    }

    /**
     * Write Sorank's single-widget Elementor document for $content_html and
     * purge the post's Elementor render caches. Shared by the create/update
     * compatibility path and by partial body patches of Sorank-shaped
     * Elementor documents (Sorank_Article_Editor).
     */
    public function write_elementor_document(int $post_id, string $content_html): void
    {
        $json = $this->elementor_data->build_for_html($content_html);
        update_post_meta($post_id, '_elementor_edit_mode', 'builder');
        update_post_meta($post_id, '_elementor_data', wp_slash($json));
        update_post_meta($post_id, '_elementor_version', $this->elementor_data->current_version());
        update_post_meta($post_id, '_elementor_template_type', 'wp-post');
        $this->purge_elementor_cache($post_id);
    }

    /**
     * Store an edited Elementor layout (widget-level body patch of a document
     * built in the Elementor editor) and purge its render caches. The edit mode,
     * Elementor version and template type of the layout are kept.
     *
     * @param string $json JSON-encoded `_elementor_data` (unslashed).
     */
    public function write_elementor_layout(int $post_id, string $json): void
    {
        update_post_meta($post_id, '_elementor_data', wp_slash($json));
        $this->purge_elementor_cache($post_id);
    }

    private function purge_elementor_cache(int $post_id, bool $clear_files = true): void
    {
        // A retroactive edit rewrites _elementor_data, but Elementor keeps serving a
        // cached render (compiled CSS files + cached element markup) that shows the OLD
        // body until the cache is rebuilt, so a freshly woven link never appears on the
        // published page. Purge this post's Elementor caches so the front-end re-renders
        // from the new document. Guarded so it is a no-op when Elementor is absent.
        delete_post_meta($post_id, '_elementor_css');
        delete_post_meta($post_id, '_elementor_page_assets');
        delete_post_meta($post_id, '_elementor_element_cache');
        if ($clear_files) {
            $this->clear_elementor_files();
        }
    }

    private function clear_elementor_files(): void
    {
        if (class_exists('\\Elementor\\Plugin')) {
            $elementor = \Elementor\Plugin::instance();
            if (isset($elementor->files_manager) && method_exists($elementor->files_manager, 'clear_cache')) {
                $elementor->files_manager->clear_cache();
            }
        }
    }

    /**
     * Download a remote image and register it in the Media Library, attached
     * to $post_id when the image belongs to a post.
     *
     * Every write sends all the images of the article again: an image this
     * post already imported from the same address is reused rather than
     * copied into the Media Library again (an update, a retry after a failed
     * attempt). Reuse never crosses posts, so the alt text of one article
     * never overwrites another's.
     *
     * @return int|\WP_Error Attachment ID on success.
     */
    public function sideload_image(string $url, string $alt = '', string $caption = '', int $post_id = 0)
    {
        $this->extend_time_limit();
        $existing_id = $post_id > 0 ? $this->find_imported_image($url, $post_id) : null;
        if ($existing_id !== null) {
            if ($alt !== '') {
                update_post_meta($existing_id, '_wp_attachment_image_alt', wp_slash($alt));
            } else {
                delete_post_meta($existing_id, '_wp_attachment_image_alt');
            }
            if ($caption !== '' && (string) get_post_field('post_excerpt', $existing_id) !== $caption) {
                wp_update_post(['ID' => $existing_id, 'post_excerpt' => $caption]);
            }
            return $existing_id;
        }

        $tmp = download_url($url, 60);
        if (is_wp_error($tmp)) {
            return new \WP_Error(
                'sorank_image_fetch_failed',
                sprintf('Could not fetch image from %s.', $url),
                ['status' => 502, 'source_url' => $url]
            );
        }

        $name = basename((string) wp_parse_url($url, PHP_URL_PATH));
        if ($name === '' || $name === '/') {
            $name = 'image.jpg';
        }

        $file_array = [
            'name' => $name,
            'tmp_name' => $tmp,
        ];

        $post_data = [];
        if ($caption !== '') {
            $post_data['post_excerpt'] = $caption;
        }
        // Stored with the attachment itself, before its thumbnails are
        // generated, so a retry recognizes even an attempt that died there.
        $post_data['meta_input'] = [self::META_SOURCE_URL => $url];

        $attachment_id = media_handle_sideload($file_array, max(0, $post_id), null, $this->with_post_author($post_data));

        if (is_wp_error($attachment_id)) {
            if (file_exists((string) $tmp)) {
                wp_delete_file((string) $tmp);
            }
            return new \WP_Error(
                'sorank_image_sideload_failed',
                $attachment_id->get_error_message(),
                ['status' => 502, 'source_url' => $url]
            );
        }

        if ($alt !== '') {
            update_post_meta((int) $attachment_id, '_wp_attachment_image_alt', wp_slash($alt));
        }

        return (int) $attachment_id;
    }

    /**
     * Returns the attachment $post_id already imported from $url, or null.
     * Images imported before the source address was recorded (plugin < 2.6.3),
     * or removed from the Media Library since, are imported once more.
     *
     * WordPress saves an image's metadata before generating its thumbnails:
     * an attempt that died in between left some sizes missing, which are
     * generated now, from where it stopped. An attempt that died before that
     * left no metadata: that copy is not reused, and the cleanup removes it
     * (Sorank_Media_Cleanup).
     */
    private function find_imported_image(string $url, int $post_id): ?int
    {
        $ids = get_posts($this->polylang->all_languages_args([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_parent' => $post_id,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One lookup per image of a Sorank publication.
            'meta_query' => [['key' => self::META_SOURCE_URL, 'value' => $url]],
            'fields' => 'ids',
            'posts_per_page' => 5,
            'orderby' => 'ID',
            'order' => 'DESC',
            'no_found_rows' => true,
        ]));
        foreach (is_array($ids) ? $ids : [] as $id) {
            $id = (int) $id;
            $metadata = wp_get_attachment_metadata($id);
            $file = get_attached_file($id);
            $attachment_url = wp_get_attachment_url($id);
            if (!is_array($metadata) || empty($metadata['file']) || !is_string($file) || !file_exists($file) ||
                !is_string($attachment_url) || $attachment_url === '') {
                continue;
            }
            // Keeps the cleanup of other writes away from it for an hour,
            // from now on (before the sizes below, which can take long).
            update_post_meta($id, Sorank_Media_Cleanup::USED_AT_META, time());
            // A cleanup that checked it before this mark may be deleting it:
            // it marks the image before reading this mark again
            // (Sorank_Media_Cleanup::delete_unused_copies).
            wp_cache_delete($id, 'posts');
            wp_cache_delete($id, 'post_meta');
            if (get_post_type($id) !== 'attachment' || !file_exists($file) ||
                (string) get_post_meta($id, Sorank_Media_Cleanup::DELETING_META, true) !== '') {
                continue;
            }
            if (function_exists('wp_get_missing_image_subsizes') && wp_get_missing_image_subsizes($id) !== []) {
                $this->extend_time_limit();
                wp_update_image_subsizes($id);
            }
            return $id;
        }

        return null;
    }

    /**
     * Give the next heavy step (one image, the final save) a fresh PHP time
     * budget of at least STEP_TIME_LIMIT, never less than the host's own limit
     * (none when it is 0). A host that forbids it keeps its limit.
     */
    protected function extend_time_limit(): void
    {
        $current = (int) ini_get('max_execution_time');
        if ($current === 0 || !function_exists('set_time_limit')) {
            return;
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- Image processing can outlast the host limit; a host policy refusing it must not break the response.
        @set_time_limit(max($current, self::STEP_TIME_LIMIT));
    }

    /**
     * Schedule the removal of the unused copies of the images a successful
     * write uses (in the background, an hour later). A failure here never
     * fails the write.
     *
     * @param int[] $used_images
     */
    public function remove_unused_image_copies(array $used_images): void
    {
        if ($used_images === []) {
            return;
        }
        try {
            $this->media_cleanup->schedule_write_cleanup($used_images);
        } catch (\Throwable $error) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Production diagnostic with the exception type only.
            error_log(sprintf('Sorank media cleanup exception type=%s', get_class($error)));
        }
    }

    /**
     * SEO fields of a create/update payload for Sorank_Seo_Meta::write(), which
     * stores them for Yoast SEO, Rank Math and the Sorank-native head output
     * (sites without an SEO plugin). Sorank owns managed articles, so a field
     * absent from the payload is cleared like before rather than left stale.
     *
     * @param array<string, mixed> $seo
     * @return array{title: string, description: string, focus_keyword: string}
     */
    private function seo_fields(array $seo): array
    {
        $fields = [];
        foreach (['title', 'description', 'focus_keyword'] as $field) {
            $value = $seo[$field] ?? '';
            $fields[$field] = is_scalar($value) ? Sorank_Seo_Meta::sanitize_text((string) $value) : '';
        }

        /** @var array{title: string, description: string, focus_keyword: string} $fields */
        return $fields;
    }

    public function require_media_includes(): void
    {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
    }
}
