<?php
/**
 * Registers and handles all /wp-json/sorank/v1/* routes.
 *
 * Every route is gated by a Bearer token permission_callback that constant-time
 * compares the provided token with the encrypted token stored in wp_options.
 * Every response carries the X-Sorank-Plugin-Version header so Sorank can
 * detect incompatible plugin versions without an extra round-trip.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_REST_Controller
{
    public const NAMESPACE = 'sorank/v1';

    /** Fallback carrier for the bearer token when the host strips Authorization. */
    public const FALLBACK_AUTH_HEADER = 'x-sorank-authorization';

    private Sorank_Token_Store $token_store;

    /**
     * Capabilities advertised by GET /site so Sorank can gate features on the
     * installed plugin without probing each route. Plugin 2.4.0 adds
     * articles.elementor_patch (body patches inside the widgets of Elementor
     * layouts) and articles.force_elementor_document (full update overwriting
     * an Elementor layout with the Sorank document).
     */
    public const CAPABILITIES = [
        'articles.read',
        'articles.patch',
        'articles.json_ld',
        'articles.elementor_patch',
        'articles.force_elementor_document',
        'articles.content_blocks',
    ];

    private Sorank_Publisher $publisher;

    private Sorank_Article_Editor $editor;

    private Sorank_Seo_Meta $seo_meta;

    private ?Sorank_IndexNow $indexnow;

    private Sorank_Polylang $polylang;

    public function __construct(Sorank_Token_Store $token_store, Sorank_Publisher $publisher, ?Sorank_Article_Editor $editor = null, ?Sorank_Seo_Meta $seo_meta = null, ?Sorank_IndexNow $indexnow = null, ?Sorank_Polylang $polylang = null)
    {
        $this->polylang = $polylang ?? new Sorank_Polylang();
        $this->token_store = $token_store;
        $this->publisher = $publisher;
        $this->indexnow = $indexnow;
        $this->seo_meta = $seo_meta ?? new Sorank_Seo_Meta();
        $this->editor = $editor ?? new Sorank_Article_Editor($publisher, null, $this->seo_meta);
    }

    public function register_hooks(): void
    {
        add_action('rest_api_init', [$this, 'register_routes']);
        add_filter('aios_whitelisted_rest_routes', [$this, 'allow_aios_rest_namespace']);
    }

    /**
     * Allow-list the Sorank namespace in All-In-One Security (AIOS).
     *
     * AIOS's "Disallow unauthorized REST requests" option answers 403 to every
     * REST request without a logged-in WordPress user before route permission
     * callbacks run, which blocks Sorank's server-to-server calls. Each Sorank
     * route still requires its Bearer token (check_bearer_token), so exempting
     * the namespace from the logged-in-user check keeps it authenticated.
     *
     * @param mixed $routes Route prefixes allow-listed by AIOS.
     * @return array<int, mixed>
     */
    public function allow_aios_rest_namespace($routes): array
    {
        $routes = is_array($routes) ? $routes : [];
        if (!in_array(self::NAMESPACE, $routes, true)) {
            $routes[] = self::NAMESPACE;
        }
        return $routes;
    }

    public function register_routes(): void
    {
        $auth = [$this, 'check_bearer_token'];

        register_rest_route(self::NAMESPACE, '/site', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_site'],
            'permission_callback' => $auth,
        ]);

        register_rest_route(self::NAMESPACE, '/categories', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_categories'],
            'permission_callback' => $auth,
        ]);

        register_rest_route(self::NAMESPACE, '/articles/check-slug', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_check_slug'],
            'permission_callback' => $auth,
        ]);

        register_rest_route(self::NAMESPACE, '/articles/by-slug', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_get_article_by_slug'],
            'permission_callback' => $auth,
        ]);

        register_rest_route(self::NAMESPACE, '/articles', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_articles'],
            'permission_callback' => $auth,
        ]);

        register_rest_route(self::NAMESPACE, '/articles', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_list_articles'],
            'permission_callback' => $auth,
            'args' => [
                'page' => ['default' => 1, 'sanitize_callback' => 'absint'],
                'per_page' => ['default' => 100, 'sanitize_callback' => 'absint'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/articles/update', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_update_article'],
            'permission_callback' => $auth,
        ]);

        register_rest_route(self::NAMESPACE, '/articles/(?P<id>\\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_get_article'],
            'permission_callback' => $auth,
            'args' => [
                'id' => ['sanitize_callback' => 'absint'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/articles/patch', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_patch_article'],
            'permission_callback' => $auth,
        ]);

        register_rest_route(self::NAMESPACE, '/articles/status', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_set_status'],
            'permission_callback' => $auth,
        ]);

        register_rest_route(self::NAMESPACE, '/disconnect', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_disconnect'],
            'permission_callback' => $auth,
        ]);
    }

    /**
     * @param \WP_REST_Request $request
     * @return true|\WP_Error
     */
    public function check_bearer_token($request)
    {
        $header = (string) ($request->get_header('authorization') ?? '');
        if ($header === '') {
            // Apache running PHP as CGI/FastCGI drops the standard Authorization
            // header before it reaches PHP. Sorank also sends the same bearer
            // token in this custom header, which such hosts forward unchanged.
            $header = (string) ($request->get_header(self::FALLBACK_AUTH_HEADER) ?? '');
        }
        if ($header === '') {
            return new \WP_Error('sorank_unauthorized', 'Missing Authorization header.', ['status' => 401]);
        }

        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return new \WP_Error('sorank_unauthorized', 'Authorization header must be Bearer.', ['status' => 401]);
        }

        $provided = trim((string) $m[1]);
        if (!$this->token_store->validate($provided)) {
            return new \WP_Error('sorank_unauthorized', 'Invalid or revoked token.', ['status' => 401]);
        }

        // Sorank sends this connection's IndexNow key on every call; only an
        // authenticated request may set the key file the site serves.
        if ($this->indexnow !== null) {
            $this->indexnow->remember_key($request->get_header(Sorank_IndexNow::HEADER));
        }

        return true;
    }

    public function handle_site(\WP_REST_Request $request): \WP_REST_Response
    {
        $payload = [
            'site_name' => (string) get_bloginfo('name'),
            'site_url' => (string) get_site_url(),
            'admin_email' => (string) get_bloginfo('admin_email'),
            'wp_version' => (string) get_bloginfo('version'),
            'capabilities' => self::CAPABILITIES,
            // SEO plugin rendering the head (yoast, rank_math, other, none). Sorank
            // only patches SEO fields where they reach the page: Yoast SEO, Rank
            // Math or the native output; another SEO plugin ignores those keys.
            'seo_plugin' => $this->seo_meta->active_plugin(),
            'plugin_version' => SORANK_VERSION,
        ];

        return $this->respond($payload, 200);
    }

    public function handle_categories(\WP_REST_Request $request): \WP_REST_Response
    {
        $categories = get_categories($this->polylang->all_languages_args([
            'hide_empty' => false,
            'orderby' => 'name',
            'order' => 'ASC',
        ]));

        $items = [];
        foreach ($categories as $cat) {
            $item = [
                'id' => (int) $cat->term_id,
                'name' => (string) $cat->name,
                'slug' => (string) $cat->slug,
                'parent' => (int) $cat->parent,
            ];
            // Multilingual site (Polylang, plugin 2.6.2): the category language,
            // so Sorank only offers an article the categories of its language.
            $language = $this->polylang->term_language((int) $cat->term_id);
            if ($language !== '') {
                $item['language'] = $language;
            }
            $items[] = $item;
        }

        return $this->respond($items, 200);
    }

    public function handle_check_slug(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        $slug = is_array($body) && !empty($body['slug']) ? sanitize_title((string) $body['slug']) : '';

        if ($slug === '') {
            return $this->respond(['code' => 'sorank_invalid_payload', 'message' => 'slug is required'], 400);
        }

        $exists = get_page_by_path($slug, OBJECT, 'post') !== null;
        return $this->respond(['exists' => $exists], 200);
    }

    /**
     * Look up a post by slug across ALL statuses (publish, draft, pending,
     * private). Returns the post's real permalink from get_permalink() so
     * Sorank does not have to guess the WordPress permalink structure.
     *
     * This complements check-slug: when Sorank detects a slug collision and
     * needs to reconcile its local state, synthesizing a URL from the slug is
     * unsafe because (a) WP can auto-suffix the slug at INSERT, (b) the
     * collision may be a media attachment that shares the slug pool, and (c)
     * permalink structures vary per site. Asking the plugin for the real
     * post is the only reliable source of truth.
     */
    public function handle_get_article_by_slug(\WP_REST_Request $request): \WP_REST_Response
    {
        $slug = sanitize_title((string) $request->get_param('slug'));

        if ($slug === '') {
            return $this->respond(['code' => 'sorank_invalid_payload', 'message' => 'slug is required'], 400);
        }

        // get_posts() returns an array of WP_Post objects. We override the
        // defaults so we get at most one post regardless of status, and skip
        // meta/term cache priming we do not need.
        $posts = get_posts([
            'name' => $slug,
            'post_type' => 'post',
            'post_status' => 'any',
            'numberposts' => 1,
            'suppress_filters' => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);

        if (empty($posts)) {
            return $this->respond(['code' => 'sorank_not_found', 'message' => 'No post matches this slug'], 404);
        }

        $post = $posts[0];

        return $this->respond([
            'post_id' => (int) $post->ID,
            'slug' => (string) $post->post_name,
            'status' => (string) $post->post_status,
            'link' => (string) get_permalink((int) $post->ID),
        ], 200);
    }

    /**
     * @return \WP_REST_Response
     */
    public function handle_articles(\WP_REST_Request $request)
    {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return $this->respond(['code' => 'sorank_invalid_payload', 'message' => 'Request body must be JSON'], 400);
        }

        $result = $this->as_pairing_user(function () use ($body) {
            return $this->publisher->publish($body);
        });

        return $this->respond_publisher_result($result);
    }

    /**
     * Return one read-only page of published posts for Sorank's source audit.
     * The response contains provider references and HTML, but never mutates a
     * post. The active SEO plugin's description is preferred over the
     * editorial excerpt.
     */
    public function handle_list_articles(\WP_REST_Request $request): \WP_REST_Response
    {
        $page = max(1, (int) $request->get_param('page'));
        $per_page = min(100, max(1, (int) $request->get_param('per_page')));
        $query = new \WP_Query([
            'post_type' => 'post',
            'post_status' => 'publish',
            'posts_per_page' => $per_page,
            'paged' => $page,
            'orderby' => 'modified',
            'order' => 'DESC',
            'no_found_rows' => false,
            'ignore_sticky_posts' => true,
        ]);

        $items = [];
        foreach ($query->posts as $post) {
            // Only the SEO plugin that renders the head is a source of truth. A
            // leftover key of an inactive plugin, an empty field or an SEO plugin
            // Sorank does not read falls back to the excerpt; the *_fallback
            // source lets Sorank replace it with the rendered head description.
            $seo = $this->seo_meta->read((int) $post->ID);
            $description_source = Sorank_Seo_Meta::description_source($seo);
            $description = $description_source === Sorank_Seo_Meta::DESCRIPTION_SOURCE_EXCERPT
                ? (string) $post->post_excerpt
                : (string) $seo['description'];

            $featured_image = get_the_post_thumbnail_url((int) $post->ID, 'full');
            $items[] = [
                'post_id' => (int) $post->ID,
                'slug' => (string) $post->post_name,
                'status' => (string) $post->post_status,
                'link' => (string) get_permalink((int) $post->ID),
                'title' => (string) get_the_title((int) $post->ID),
                'content_html' => (string) $post->post_content,
                'meta_description' => $description,
                'meta_description_source' => $description_source,
                'featured_image_url' => is_string($featured_image) ? $featured_image : '',
                'modified_gmt' => (string) get_post_modified_time('c', true, $post),
                'revision' => (string) $post->post_modified_gmt,
            ];
        }

        return $this->respond([
            'items' => $items,
            'total' => (int) $query->found_posts,
            'next_page' => $page < (int) $query->max_num_pages ? $page + 1 : null,
        ], 200);
    }

    /**
     * Update an already-published post in place. The body carries the same
     * content shape as create plus a `post_id` identifying the target post.
     *
     * @return \WP_REST_Response
     */
    public function handle_update_article(\WP_REST_Request $request)
    {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return $this->respond(['code' => 'sorank_invalid_payload', 'message' => 'Request body must be JSON'], 400);
        }

        $post_id = isset($body['post_id']) ? (int) $body['post_id'] : 0;

        $result = $this->as_pairing_user(function () use ($post_id, $body) {
            return $this->publisher->update($post_id, $body);
        });

        return $this->respond_publisher_result($result);
    }

    /**
     * Flip a post between published and draft (unpublish / re-publish) without
     * touching its content. Body: { post_id, status: "publish"|"draft" }.
     *
     * @return \WP_REST_Response
     */
    public function handle_set_status(\WP_REST_Request $request)
    {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return $this->respond(['code' => 'sorank_invalid_payload', 'message' => 'Request body must be JSON'], 400);
        }

        $post_id = isset($body['post_id']) ? (int) $body['post_id'] : 0;
        $status = isset($body['status']) ? (string) $body['status'] : '';

        $result = $this->as_pairing_user(function () use ($post_id, $status) {
            return $this->publisher->set_status($post_id, $status);
        });

        return $this->respond_publisher_result($result);
    }

    /**
     * Full single-post read used by Sorank audit fixes to snapshot a post
     * before a patch and to re-apply fixes on the live body.
     */
    public function handle_get_article(\WP_REST_Request $request): \WP_REST_Response
    {
        $result = $this->editor->read((int) $request->get_param('id'));

        return $this->respond_publisher_result($result);
    }

    /**
     * Partial update of an existing post. Only the keys present in the body
     * are written; see Sorank_Article_Editor::patch() for the contract.
     */
    public function handle_patch_article(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return $this->respond(['code' => 'sorank_invalid_payload', 'message' => 'Request body must be JSON'], 400);
        }

        $result = $this->as_pairing_user(function () use ($body) {
            return $this->editor->patch($body);
        });

        return $this->respond_publisher_result($result);
    }

    /** Post columns that WordPress's save filters (kses) rewrite on every save. */
    private const PRESERVED_COLUMNS = ['post_content', 'post_content_filtered', 'post_title', 'post_excerpt'];

    /**
     * Run a token-authenticated post write with the pairing user's capabilities.
     *
     * Bearer-token requests carry no WordPress session. The write runs as the
     * administrator who paired the site, so wp_set_current_user() makes
     * kses_init() apply that user's real unfiltered_html capability: a
     * single-site administrator keeps iframes, scripts, forms, SVG and inline
     * styles exactly like their own saves, while a multisite site
     * administrator who is not a super admin, a site defining
     * DISALLOW_UNFILTERED_HTML, or a site whose pairing user is unknown
     * (paired before 2.3.0, or the user was deleted) keeps the HTML filter.
     *
     * When the filter applies, a Sorank body sent with the write is filtered
     * like the same user's own edit. A column the write does not change (the
     * body of a metadata-only patch or a status change, for example) is put
     * back byte-identical, because wp_update_post() re-saves every stored
     * column and kses would otherwise strip markup Sorank never sent.
     *
     * @param callable(): mixed $write
     * @return mixed
     */
    private function as_pairing_user(callable $write)
    {
        Sorank_Fatal_Error_Report::watch();
        $previous_user = get_current_user_id();
        $paired_user = $this->token_store->get_paired_user_id();
        if ($paired_user > 0 && get_userdata($paired_user) instanceof \WP_User) {
            wp_set_current_user($paired_user);
        }
        // WordPress runs kses_init() on set_current_user; run it again in case
        // that hook was removed so the filters always match the current user.
        kses_init();

        $preserve = null;
        if (has_filter('content_save_pre', 'wp_filter_post_kses') !== false) {
            $preserve = static function ($data, $postarr, $unsanitized_postarr = null) {
                return self::keep_unchanged_columns($data, $postarr, $unsanitized_postarr);
            };
            add_filter('wp_insert_post_data', $preserve, PHP_INT_MAX, 3);
        }

        try {
            // Authorship is not part of the pairing: posts and attachments
            // keep the author of the REST request itself, as before 2.3.0.
            return $this->publisher->with_author($previous_user, $write);
        } finally {
            if ($preserve !== null) {
                remove_filter('wp_insert_post_data', $preserve, PHP_INT_MAX);
            }
            wp_set_current_user($previous_user);
            kses_init();
        }
    }

    /**
     * wp_insert_post_data callback (its $unsanitized_postarr argument exists
     * since WordPress 5.4.1): on an update, restore the stored value of
     * each preserved column whose submitted value equals what is stored, so
     * save filters cannot alter a column the write did not change. Columns
     * the write changes keep their filtered value.
     *
     * @param array<string, mixed>      $data                Slashed, sanitized post data about to be saved.
     * @param array<string, mixed>      $postarr             Sanitized post array.
     * @param array<string, mixed>|null $unsanitized_postarr Slashed post array as submitted.
     * @return array<string, mixed>
     */
    public static function keep_unchanged_columns($data, $postarr, $unsanitized_postarr): array
    {
        $data = is_array($data) ? $data : [];
        // Only updates carry an ID; an insert has no stored column to keep.
        $post_id = is_array($postarr) && isset($postarr['ID']) ? (int) $postarr['ID'] : 0;
        if ($post_id <= 0 || !is_array($unsanitized_postarr)) {
            return $data;
        }
        $stored = get_post($post_id);
        if (!($stored instanceof \WP_Post)) {
            return $data;
        }
        foreach (self::PRESERVED_COLUMNS as $column) {
            if (!array_key_exists($column, $data) || !array_key_exists($column, $unsanitized_postarr)) {
                continue;
            }
            $current = (string) $stored->{$column};
            if (wp_unslash((string) $unsanitized_postarr[$column]) === $current) {
                $data[$column] = wp_slash($current);
            }
        }

        return $data;
    }

    public function handle_disconnect(\WP_REST_Request $request): \WP_REST_Response
    {
        $this->token_store->clear();
        return $this->respond(['success' => true], 200);
    }

    /**
     * Translate a publisher return value (success array or WP_Error) into a REST
     * response, mapping the WP_Error status code when present. Shared by the
     * create, update and status handlers so error mapping stays consistent.
     *
     * @param array<string, mixed>|\WP_Error $result
     */
    private function respond_publisher_result($result): \WP_REST_Response
    {
        if (is_wp_error($result)) {
            /** @var \WP_Error $result */
            $data = $result->get_error_data();
            $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 500;
            $payload = [
                'code' => (string) $result->get_error_code(),
                'message' => (string) $result->get_error_message(),
            ];
            // Errors may expose extra machine-readable fields (e.g. the current
            // revision of a source_changed conflict) under data.response.
            if (is_array($data) && isset($data['response']) && is_array($data['response'])) {
                $payload = array_merge($data['response'], $payload);
            }
            return $this->respond($payload, $status);
        }

        return $this->respond($result, 200);
    }

    /**
     * @param mixed $data
     */
    private function respond($data, int $status): \WP_REST_Response
    {
        // Embed the plugin version in the body of every object response (success
        // and error) so Sorank can detect it even when a security / optimization
        // / caching layer (SiteGround "Hide WordPress version", Wordfence,
        // Cloudflare) strips the X-Sorank-Plugin-Version response header. List
        // payloads (e.g. the /categories array) cannot carry a sibling key and
        // self-identify by their shape, so they are left untouched.
        if (is_array($data) && ! $this->is_list($data) && ! isset($data['plugin_version'])) {
            $data['plugin_version'] = SORANK_VERSION;
        }

        $response = new \WP_REST_Response($data, $status);
        $response->header('X-Sorank-Plugin-Version', SORANK_VERSION);
        return $response;
    }

    /**
     * Whether $arr is a sequential, zero-indexed array (a JSON array) rather
     * than an associative one (a JSON object). The empty array counts as a list.
     * Polyfills array_is_list() (PHP 8.1+) for the plugin's 7.4 baseline so
     * respond() only injects plugin_version into object payloads.
     *
     * @param array<mixed> $arr
     */
    private function is_list(array $arr): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($arr);
        }

        $expected = 0;
        foreach ($arr as $key => $_) {
            if ($key !== $expected) {
                return false;
            }
            $expected++;
        }

        return true;
    }
}
