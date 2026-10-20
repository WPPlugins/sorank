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

    private Sorank_Publisher $publisher;

    public function __construct(Sorank_Token_Store $token_store, Sorank_Publisher $publisher)
    {
        $this->token_store = $token_store;
        $this->publisher = $publisher;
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

        register_rest_route(self::NAMESPACE, '/articles/update', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_update_article'],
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

        return true;
    }

    public function handle_site(\WP_REST_Request $request): \WP_REST_Response
    {
        $payload = [
            'site_name' => (string) get_bloginfo('name'),
            'site_url' => (string) get_site_url(),
            'admin_email' => (string) get_bloginfo('admin_email'),
            'wp_version' => (string) get_bloginfo('version'),
            'plugin_version' => SORANK_VERSION,
        ];

        return $this->respond($payload, 200);
    }

    public function handle_categories(\WP_REST_Request $request): \WP_REST_Response
    {
        $categories = get_categories([
            'hide_empty' => false,
            'orderby' => 'name',
            'order' => 'ASC',
        ]);

        $items = [];
        foreach ($categories as $cat) {
            $items[] = [
                'id' => (int) $cat->term_id,
                'name' => (string) $cat->name,
                'slug' => (string) $cat->slug,
                'parent' => (int) $cat->parent,
            ];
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

        $result = $this->publisher->publish($body);

        return $this->respond_publisher_result($result);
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

        $result = $this->publisher->update($post_id, $body);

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

        $result = $this->publisher->set_status($post_id, $status);

        return $this->respond_publisher_result($result);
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
            return $this->respond(
                [
                    'code' => (string) $result->get_error_code(),
                    'message' => (string) $result->get_error_message(),
                ],
                $status
            );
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
