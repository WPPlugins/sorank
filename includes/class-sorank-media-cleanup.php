<?php
/**
 * Removes the redundant copies of the images Sorank put in the Media Library.
 *
 * Before plugin 2.6.3 every publish attempt and every update uploaded each
 * image of the article again, and until 2.6.4 an attempt that died while
 * WordPress generated the thumbnails was not recognized by the next one. A
 * failed attempt, or an update, left an unused copy behind, which WordPress names after the first one with a "-N" suffix
 * ("photo-1.webp", "photo-2.webp"...). A copy is deleted only when all of
 * these hold:
 *
 * - Sorank uploaded both the copy and the image it duplicates: they carry
 *   the address Sorank imported them from (plugin 2.6.3), or their file
 *   name holds the identifier Sorank gives its images;
 * - it is the same image as one a Sorank article uses: same file name once
 *   that suffix is removed, same extension and byte-identical content, in a
 *   file of its own (no other attachment points to it);
 * - it is attached to no post (Sorank attaching its own image to its
 *   own article aside, unless that article shows a gallery of its
 *   attached images), no plugin recorded data on it (image optimizers aside), and
 *   nothing uses it: no post or page content or excerpt (revisions aside,
 *   autosaves included), comment, post, term, user or comment metadata,
 *   category description, link, setting or widget names its file or its
 *   ID, and no plugin table references it;
 * - every lookup answered, within its time budget: a failed or unfinished
 *   check keeps the copy;
 * - neither its upload nor its last reuse by a Sorank write is less than an
 *   hour old, so a write in progress never loses an image.
 *
 * A successful Sorank write schedules the cleanup of its images an hour
 * later, in the background (wp-cron), so the copies of its failed attempts
 * are old enough by then and the write itself stays fast. Once per site, a
 * background sweep runs over every Sorank article for the copies earlier
 * versions left behind.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Media_Cleanup
{
    /** One batch of the one-time sweep over the Sorank articles. */
    public const CRON_HOOK = 'sorank_media_cleanup';
    /** The cleanup of the images of one successful write. */
    public const CRON_HOOK_WRITE = 'sorank_media_cleanup_write';
    /** Marker of the completed one-time sweep. */
    public const OPTION_SWEEP = 'sorank_media_cleanup';
    /** ID of the last Sorank article the running sweep checked. */
    public const OPTION_SWEEP_CURSOR = 'sorank_media_cleanup_cursor';
    /** Last time a Sorank write reused the image (Unix time). */
    public const USED_AT_META = '_sorank_image_used_at';
    /** Set just before the cleanup deletes the image: a write no longer reuses it. */
    public const DELETING_META = '_sorank_image_deleting';
    private const SWEEP_VERSION = '1';
    private const SWEEP_BATCH = 20;
    /** A batch stops after this many seconds and resumes in the next one. */
    private const BATCH_SECONDS = 20;
    /** The checks of one copy that last longer keep it. */
    private const COPY_SECONDS = 20;
    /** An image younger than this may belong to a write in progress. */
    private const MIN_AGE = 3600;
    /** Rows read per page of a lookup (their values are read one at a time). */
    private const LOOKUP_PAGE = 200;
    /**
     * Metadata that never references an attachment by ID or file name: the
     * attachment's own file data, edit locks, store and SEO figures, render
     * caches.
     */
    private const ID_FREE_META = [
        '_wp_attached_file',
        '_wp_attachment_metadata',
        '_wp_attachment_backup_sizes',
        '_wp_attachment_image_alt',
        '_edit_lock',
        '_edit_last',
        '_wp_old_slug',
        '_wp_old_date',
        '_wp_page_template',
        '_wp_trash_meta_time',
        '_sorank_source_url',
        '_sorank_image_used_at',
        '_sorank_image_deleting',
        '_price',
        '_regular_price',
        '_sale_price',
        '_stock',
        'total_sales',
        '_wc_average_rating',
        '_wc_review_count',
        '_order_key',
        '_cart_hash',
        '_order_total',
        '_yoast_wpseo_linkdex',
        '_yoast_wpseo_content_score',
        'rank_math_seo_score',
        '_elementor_css',
        '_elementor_version',
        '_elementor_pro_version',
    ];
    /**
     * The metadata a copy may carry itself. Any other key (a page builder, a
     * gallery or slider plugin registering the image, a site icon or header
     * crop) keeps it.
     */
    private const OWN_META = [
        '_wp_attached_file',
        '_wp_attachment_metadata',
        '_wp_attachment_backup_sizes',
        '_wp_attachment_image_alt',
        '_edit_lock',
        '_edit_last',
        '_wp_old_slug',
        '_wp_old_date',
        '_sorank_source_url',
        '_sorank_image_used_at',
        '_sorank_image_deleting',
    ];
    /** Image optimizers record every upload: their data is not a use. */
    private const OPTIMIZER_META = '/^(?:_imagify_|wp-smpro-smush-data$|wp-smush-|_shortpixel_|ewww_image_optimizer)/';
    /**
     * The names Sorank gives its images, with WordPress's "-N" suffixes:
     * article images "article-<uuid>", "article-<uuid>-img-N" and
     * "article-<uuid>-upload-<uuid>", product images "image-N-<sha256>",
     * stored images "<uuid>" (and gallery thumbnails "<uuid>.thumb_"),
     * compressed images "<32 hex>". Sorank writes identifiers in lowercase
     * and converts these images to WebP: a camera's "4C0E6F2F-...jpeg" or a
     * downloaded "<32 hex>.jpg" is a customer file.
     */
    private const SORANK_NAME = '/^(?:article-(?:UUID)(?:-(?:img-\\d+|upload-(?:UUID)))?|image-\\d+-[0-9a-f]{64}|(?:UUID)(?:\\.thumb_?)?|[0-9a-f]{32})(?:-\\d+)*\\.webp$/';
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    /** Text column types of the plugin tables, searched for the file name and the ID. */
    private const TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json'];
    /** Integer column types of the plugin tables, searched for the ID when their name designates a media. */
    private const INTEGER_TYPES = ['int', 'bigint', 'mediumint', 'smallint'];
    private const MEDIA_COLUMN = '/image|img|media|attachment|thumb|photo|picture|logo|icon|gallery|banner|background|avatar|cover|file/i';

    /** @var \wpdb|null */
    private $db;
    /** @var array<string, array{text: string[], ids: string[]}>|null Columns of the plugin tables, read once. */
    private $plugin_columns;

    /**
     * @param \wpdb|null $database Defaults to the global $wpdb.
     */
    public function __construct($database = null)
    {
        global $wpdb;
        $this->db = $database ?? $wpdb;
    }

    public function register_hooks(): void
    {
        add_action(self::CRON_HOOK, [$this, 'run_sweep_batch']);
        add_action(self::CRON_HOOK_WRITE, [$this, 'delete_unused_copies']);
        add_action('init', [$this, 'maybe_schedule_sweep']);
    }

    /**
     * Clean up the copies of the images a successful write uses, once its
     * failed attempts' copies are old enough.
     *
     * @param int[] $used_ids
     */
    public function schedule_write_cleanup(array $used_ids): void
    {
        $used = array_values(array_unique(array_map('intval', $used_ids)));
        if ($used !== []) {
            wp_schedule_single_event(time() + self::MIN_AGE + MINUTE_IN_SECONDS, self::CRON_HOOK_WRITE, [$used]);
        }
    }

    /** Queue the next sweep batch until the sweep is complete. */
    public function maybe_schedule_sweep(): void
    {
        if (get_option(self::OPTION_SWEEP) === self::SWEEP_VERSION) {
            return;
        }
        if (wp_next_scheduled(self::CRON_HOOK) !== false) {
            return;
        }
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CRON_HOOK);
    }

    /**
     * One batch of the sweep: the images of the next Sorank articles, in ID
     * order. The cursor moves before each article, so a batch the host stops
     * resumes after it instead of retrying it forever.
     *
     * @return array{deleted: int, done: bool}
     */
    public function run_sweep_batch(): array
    {
        if ($this->db === null) {
            return ['deleted' => 0, 'done' => false];
        }
        $started = time();
        $cursor = max(0, (int) get_option(self::OPTION_SWEEP_CURSOR, 0));
        $post_ids = $this->rows($this->db->prepare(
            "SELECT DISTINCT p.ID FROM {$this->db->posts} p INNER JOIN {$this->db->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'post' AND p.ID > %d ORDER BY p.ID ASC LIMIT %d",
            '_sorank_source_article_id',
            $cursor,
            self::SWEEP_BATCH
        ));
        if ($post_ids === null) {
            // The database failed: the next batch tries again.
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::CRON_HOOK);
            return ['deleted' => 0, 'done' => false];
        }
        $post_ids = array_map('intval', $post_ids);

        $deleted = 0;
        $finished = 0;
        foreach ($post_ids as $post_id) {
            if (time() - $started >= self::BATCH_SECONDS) {
                break;
            }
            update_option(self::OPTION_SWEEP_CURSOR, $post_id, false);
            $deleted += $this->delete_unused_copies($this->images_of_post($post_id));
            $finished++;
        }

        if ($finished === count($post_ids) && count($post_ids) < self::SWEEP_BATCH) {
            update_option(self::OPTION_SWEEP, self::SWEEP_VERSION);
            delete_option(self::OPTION_SWEEP_CURSOR);
            return ['deleted' => $deleted, 'done' => true];
        }
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CRON_HOOK);

        return ['deleted' => $deleted, 'done' => false];
    }

    /** The clock of the time budgets (Unix time). */
    protected function now(): int
    {
        return time();
    }

    /** At least a minute for the next step, never less than the host's own limit. */
    private function extend_time_limit(): void
    {
        $current = (int) ini_get('max_execution_time');
        if ($current === 0 || !function_exists('set_time_limit')) {
            return;
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- Background batch; a host policy refusing it keeps its own limit.
        @set_time_limit(max($current, MINUTE_IN_SECONDS));
    }

    /**
     * The attachments a post uses: its featured image and the images of its
     * content (block image IDs and Media Library URLs). Only those Sorank
     * uploaded are cleaned up (delete_unused_copies).
     *
     * @return int[]
     */
    public function images_of_post(int $post_id): array
    {
        $ids = [(int) get_post_thumbnail_id($post_id)];
        $content = (string) get_post_field('post_content', $post_id);
        if (preg_match_all('/wp-image-(\d+)/', $content, $matches)) {
            foreach ($matches[1] as $id) {
                $ids[] = (int) $id;
            }
        }
        if (preg_match_all('/<img\s[^>]*src=["\']([^"\']+)["\']/i', $content, $matches)) {
            foreach ($matches[1] as $url) {
                $ids[] = (int) attachment_url_to_postid($url);
            }
        }

        return array_values(array_unique(array_filter($ids, static function (int $id): bool {
            return $id > 0;
        })));
    }

    /**
     * Delete the unused copies of the given attachments, which are in use.
     *
     * @param mixed $used_ids int[] (also the argument of the scheduled event).
     * @return int Number of copies deleted.
     */
    public function delete_unused_copies($used_ids): int
    {
        if ($this->db === null || !is_array($used_ids)) {
            return 0;
        }
        $used = array_values(array_unique(array_map('intval', $used_ids)));
        $deleted = 0;
        foreach ($used as $id) {
            if (!$this->uploaded_by_sorank($id)) {
                continue;
            }
            foreach ($this->copies_of($id) as $copy) {
                if (in_array($copy, $used, true) || !$this->uploaded_by_sorank($copy) || !$this->old_enough($copy) ||
                    $this->shares_its_file($copy)) {
                    continue;
                }
                $this->extend_time_limit();
                if ($this->is_used($copy)) {
                    continue;
                }
                // A Sorank write may have reused it during the checks: the mark
                // is set before reading its last reuse again, and a write
                // checks the mark after recording its reuse
                // (Sorank_Publisher::find_imported_image), so one of them backs off.
                update_post_meta($copy, self::DELETING_META, time());
                wp_cache_delete($copy, 'post_meta');
                if (!$this->old_enough($copy)) {
                    delete_post_meta($copy, self::DELETING_META);
                    continue;
                }
                if (wp_delete_attachment($copy, true)) {
                    $deleted++;
                } else {
                    delete_post_meta($copy, self::DELETING_META);
                }
            }
        }

        return $deleted;
    }

    /** Whether Sorank uploaded the attachment (recorded since 2.6.3, or named so before). */
    private function uploaded_by_sorank(int $id): bool
    {
        if ((string) get_post_meta($id, Sorank_Publisher::META_SOURCE_URL, true) !== '') {
            return true;
        }
        $file = $this->original_file($id);

        return $file !== null && preg_match(str_replace('UUID', self::UUID, self::SORANK_NAME), basename($file)) === 1;
    }

    /**
     * The other attachments holding the same image as $id.
     *
     * @return int[]
     */
    private function copies_of(int $id): array
    {
        $file = $this->original_file($id);
        if ($file === null) {
            return [];
        }
        [$stem, $extension] = $this->split_name($file);
        // "photo-2" may be the second copy of "photo" or an original named so:
        // both roots are tried, the content comparison settles it.
        $roots = [$stem];
        if (preg_match('/^(.+)-\d+$/', $stem, $match)) {
            $roots[] = $match[1];
        }

        $candidates = [];
        foreach ($roots as $root) {
            $rows = $this->rows($this->db->prepare(
                "SELECT post_id FROM {$this->db->postmeta} WHERE meta_key = %s AND meta_value LIKE %s LIMIT %d",
                '_wp_attached_file',
                '%' . $this->db->esc_like($root) . '%',
                self::LOOKUP_PAGE
            ));
            foreach ($rows ?? [] as $candidate) {
                $candidates[(int) $candidate] = true;
            }
        }
        unset($candidates[$id]);

        $copies = [];
        $hash = null;
        foreach (array_keys($candidates) as $candidate) {
            $candidate_file = $this->original_file($candidate);
            if ($candidate_file === null || get_post_type($candidate) !== 'attachment' || $this->same_path($candidate_file, $file)) {
                continue;
            }
            [$candidate_stem, $candidate_extension] = $this->split_name($candidate_file);
            if (strtolower($candidate_extension) !== strtolower($extension) || !$this->same_name($candidate_stem, $roots)) {
                continue;
            }
            if (filesize($candidate_file) !== filesize($file)) {
                continue;
            }
            $hash = $hash ?? sha1_file($file);
            if ($hash === false || sha1_file($candidate_file) !== $hash) {
                continue;
            }
            $copies[] = $candidate;
        }

        return $copies;
    }

    /**
     * Whether $stem is one of the roots or a root with WordPress's "-N" suffix.
     *
     * @param string[] $roots
     */
    private function same_name(string $stem, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($stem === $root || preg_match('/^' . preg_quote($root, '/') . '-\d+$/', $stem)) {
                return true;
            }
        }

        return false;
    }

    private function same_path(string $a, string $b): bool
    {
        $real_a = realpath($a);
        $real_b = realpath($b);

        return $a === $b || ($real_a !== false && $real_a === $real_b);
    }

    /**
     * Whether another attachment points to the same file (a media translation,
     * a duplicated entry): deleting this one would delete their file. In
     * doubt (a failed lookup), it does.
     */
    private function shares_its_file(int $id): bool
    {
        $attached = (string) get_post_meta($id, '_wp_attached_file', true);
        if ($attached === '') {
            return true;
        }
        $other = $this->value($this->db->prepare(
            "SELECT post_id FROM {$this->db->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id <> %d LIMIT 1",
            '_wp_attached_file',
            $attached,
            $id
        ));

        return $other !== null;
    }

    /**
     * Whether something on the site uses the attachment: a post it is
     * attached to, data a plugin recorded on it, its ID or its file name in
     * WordPress's tables, its file name in a plugin's tables. In doubt (a
     * failed lookup, checks that outlast COPY_SECONDS) it is used.
     */
    private function is_used(int $id): bool
    {
        if ($this->attached_to_a_post_using_it($id) || $this->carries_plugin_data($id)) {
            return true;
        }
        $names = $this->file_names($id);
        if ($names === []) {
            return true;
        }
        $deadline = $this->now() + self::COPY_SECONDS;
        foreach ($this->core_sources($id) as $source) {
            if ($this->source_uses($source, $id, $names, $deadline)) {
                return true;
            }
        }

        return $this->plugin_tables_use($id, $names, $deadline);
    }

    /**
     * Whether the attachment's post may display it for being attached to it.
     * Sorank attaches the images it imports to their article (2.6.3), the
     * copies of an attempt that died included: for a Sorank image attached
     * to a Sorank article, that alone is not a use, the lookups below find the article's real uses,
     * unless the article shows a gallery of its attached images. Any other
     * attachment counts as used by its post.
     */
    private function attached_to_a_post_using_it(int $id): bool
    {
        $parent = (int) wp_get_post_parent_id($id);
        if ($parent <= 0) {
            return false;
        }
        if (!$this->uploaded_by_sorank($id) ||
            (string) get_post_meta($parent, '_sorank_source_article_id', true) === '') {
            return true;
        }
        $content = (string) get_post_field('post_content', $parent);

        return strpos($content, '[gallery') !== false || strpos($content, 'wp:gallery') !== false;
    }

    /** Whether a plugin recorded data on the attachment itself (image optimizers aside). */
    private function carries_plugin_data(int $id): bool
    {
        $keys = $this->rows($this->db->prepare(
            "SELECT meta_key FROM {$this->db->postmeta} WHERE post_id = %d",
            $id
        ));
        if ($keys === null) {
            return true;
        }
        foreach ($keys as $key) {
            if (!in_array((string) $key, self::OWN_META, true) && preg_match(self::OPTIMIZER_META, (string) $key) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The file names that designate the attachment (its uploaded file and the
     * one WordPress serves), each with the pattern that matches it as a whole
     * file name, also as its "-scaled" version, one of its sizes or
     * URL-encoded: "photo-2" never matches "photo-2-1.webp" nor
     * "my-photo-2.webp".
     *
     * @return array<int, array{0: string, 1: string, 2: string[]}> [LIKE needle
     *         of the name, pattern, LIKE needles of the whole file names]
     */
    private function file_names(int $id): array
    {
        $names = [];
        foreach (array_filter([$this->original_file($id), get_attached_file($id)]) as $file) {
            [$stem, $extension] = $this->split_name((string) $file);
            $stem = (string) preg_replace('/-scaled$/', '', $stem);
            $names[$stem . '.' . $extension] = [
                '%' . $this->db->esc_like($stem) . '%',
                '#(?:(?<![\w.-])|(?<=%2F))' . preg_quote($stem, '#') . '(?:-scaled)?(?:-\d+x\d+)?\.' . preg_quote($extension, '#') . '#i',
                [
                    '%' . $this->db->esc_like($stem . '.' . $extension) . '%',
                    '%' . $this->db->esc_like($stem . '-scaled.' . $extension) . '%',
                    '%' . $this->db->esc_like($stem . '-') . '%x%' . $this->db->esc_like('.' . $extension) . '%',
                ],
            ];
        }

        return array_values($names);
    }

    /**
     * WordPress's tables that may reference an attachment: post and page
     * content and excerpts (revisions aside, unsaved autosaves included),
     * post, term and user metadata, category descriptions, comments and
     * their metadata, link images, settings and widgets (caches and
     * scheduled tasks aside). WPBakery's raw HTML blocks are encoded: the
     * rows holding one are read too (stored_value_uses decodes them).
     *
     * @return array<int, array{table: string, key: string, columns: string[], filter: string, args: array<int, mixed>, encoded?: bool}>
     */
    private function core_sources(int $id): array
    {
        $db = $this->db;
        $skipped = implode(', ', array_fill(0, count(self::ID_FREE_META), '%s'));

        return [
            [
                'table' => $db->posts,
                'key' => 'ID',
                'columns' => ['post_content', 'post_excerpt'],
                'filter' => "ID <> %d AND (post_type <> 'revision' OR post_name LIKE %s)",
                'args' => [$id, '%' . $db->esc_like('-autosave-v') . '%'],
                'encoded' => true,
            ],
            [
                'table' => $db->postmeta,
                'key' => 'meta_id',
                'columns' => ['meta_value'],
                'filter' => "post_id <> %d AND meta_key NOT IN ({$skipped})",
                'args' => array_merge([$id], self::ID_FREE_META),
                'encoded' => true,
            ],
            ['table' => $db->termmeta, 'key' => 'meta_id', 'columns' => ['meta_value'], 'filter' => '', 'args' => []],
            ['table' => $db->term_taxonomy, 'key' => 'term_taxonomy_id', 'columns' => ['description'], 'filter' => '', 'args' => []],
            ['table' => $db->usermeta, 'key' => 'umeta_id', 'columns' => ['meta_value'], 'filter' => '', 'args' => []],
            ['table' => $db->comments, 'key' => 'comment_ID', 'columns' => ['comment_content'], 'filter' => '', 'args' => []],
            ['table' => $db->commentmeta, 'key' => 'meta_id', 'columns' => ['meta_value'], 'filter' => '', 'args' => []],
            ['table' => $db->links, 'key' => 'link_id', 'columns' => ['link_image'], 'filter' => '', 'args' => []],
            [
                'table' => $db->options,
                'key' => 'option_id',
                'columns' => ['option_value'],
                'filter' => 'option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN (%s, %s)',
                'args' => [$db->esc_like('_transient_') . '%', $db->esc_like('_site_transient_') . '%', 'cron', 'rewrite_rules'],
                'encoded' => true,
            ],
        ];
    }

    /**
     * Whether a row of the source references the attachment by ID or by file
     * name. The rows that may (the number with no digit around it, or the
     * name) are listed by page, and their values read one at a time, so a
     * large page builder value never loads with hundreds of others.
     *
     * @param array{table: string, key: string, columns: string[], filter: string, args: array<int, mixed>, encoded?: bool} $source
     * @param array<int, array{0: string, 1: string, 2: string[]}> $names
     */
    private function source_uses(array $source, int $id, array $names, int $deadline): bool
    {
        $db = $this->db;
        $key = $source['key'];
        $conditions = [];
        $args = $source['args'];
        foreach ($source['columns'] as $column) {
            $conditions[] = "({$column} LIKE %s AND {$column} REGEXP %s)";
            $args[] = '%' . $db->esc_like((string) $id) . '%';
            $args[] = '(^|[^0-9])' . $id . '([^0-9]|$)';
            foreach ($names as [$like]) {
                $conditions[] = "{$column} LIKE %s";
                $args[] = $like;
            }
            if ($source['encoded'] ?? false) {
                $conditions[] = "{$column} LIKE %s";
                $args[] = '%' . $db->esc_like('[vc_raw_html') . '%';
            }
        }
        $where = ($source['filter'] !== '' ? $source['filter'] . ' AND ' : '') . '(' . implode(' OR ', $conditions) . ')';
        $value = count($source['columns']) === 1 ? $source['columns'][0] : "CONCAT_WS(' ', " . implode(', ', $source['columns']) . ')';

        $after = 0;
        do {
            if ($this->now() > $deadline) {
                return true;
            }
            $rows = $this->rows($db->prepare(
                "SELECT {$key} FROM {$source['table']} WHERE {$where} AND {$key} > %d ORDER BY {$key} ASC LIMIT %d",
                ...array_merge($args, [$after, self::LOOKUP_PAGE])
            ));
            if ($rows === null) {
                return true;
            }
            foreach ($rows as $row) {
                $after = (int) $row;
                $stored = $this->value($db->prepare("SELECT {$value} FROM {$source['table']} WHERE {$key} = %d", $after));
                if ($stored === false) {
                    return true;
                }
                if ($stored !== null && $this->stored_value_uses((string) $stored, $id, $names)) {
                    return true;
                }
            }
        } while (count($rows) === self::LOOKUP_PAGE);

        return false;
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: string[]}> $names
     */
    private function stored_value_uses(string $stored, int $id, array $names): bool
    {
        // WPBakery stores a raw HTML block as base64 of its URL-encoded HTML.
        if (strpos($stored, '[vc_raw_html') !== false && preg_match_all('#\\[vc_raw_html[^\\]]*\\](.*?)\\[/vc_raw_html\\]#s', $stored, $blocks)) {
            foreach ($blocks[1] as $block) {
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reads WPBakery's own encoding of a raw HTML block.
                $stored .= ' ' . rawurldecode((string) base64_decode(trim((string) $block), true));
            }
        }
        foreach ($names as [, $pattern]) {
            if (preg_match($pattern, $stored) === 1) {
                return true;
            }
        }

        return $this->stored_value_references($stored, $id);
    }

    /**
     * Whether a plugin's own table (sliders, galleries, form or page builders,
     * custom content types) references the attachment: its file name with
     * its extension, or its ID as a whole number in a text column or as the
     * value of a column named for a media. An SEO plugin's index of the
     * attachment's own page is not a use. A row found is not read back:
     * plugins store all kinds of numbers, and a doubt keeps the copy.
     *
     * @param array<int, array{0: string, 1: string, 2: string[]}> $names
     */
    private function plugin_tables_use(int $id, array $names, int $deadline): bool
    {
        $tables = $this->plugin_columns();
        if ($tables === null || $names === []) {
            return true;
        }
        foreach ($tables as $table => $columns) {
            if ($this->now() > $deadline) {
                return true;
            }
            $conditions = [];
            $args = [];
            foreach ($columns['text'] as $column) {
                $quoted = $this->quote_name($column);
                foreach ($names as [, , $likes]) {
                    foreach ($likes as $like) {
                        $conditions[] = "{$quoted} LIKE %s";
                        $args[] = $like;
                    }
                }
                $conditions[] = "({$quoted} LIKE %s AND {$quoted} REGEXP %s)";
                $args[] = '%' . $this->db->esc_like((string) $id) . '%';
                $args[] = '(^|[^0-9])' . $id . '([^0-9]|$)';
            }
            foreach ($columns['ids'] as $column) {
                $conditions[] = $this->quote_name($column) . ' = %d';
                $args[] = $id;
            }
            if ($conditions === []) {
                continue;
            }
            $where = '(' . implode(' OR ', $conditions) . ')';
            if (substr($table, -strlen('yoast_indexable')) === 'yoast_indexable' && in_array('object_sub_type', $columns['text'], true)) {
                $where .= " AND NOT (COALESCE(object_type, '') = %s AND COALESCE(object_sub_type, '') = %s AND COALESCE(object_id, 0) = %d)";
                array_push($args, 'post', 'attachment', $id);
            }
            $found = $this->value($this->db->prepare(
                'SELECT 1 FROM ' . $this->quote_name($table) . " WHERE {$where} LIMIT 1",
                ...$args
            ));
            if ($found !== null) {
                return true;
            }
        }

        return false;
    }

    private function quote_name(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * The columns of the site's tables that WordPress itself does not
     * create: text columns, and integer columns named for a media; null when
     * they cannot be listed.
     *
     * @return array<string, array{text: string[], ids: string[]}>|null
     */
    private function plugin_columns(): ?array
    {
        if ($this->plugin_columns !== null) {
            return $this->plugin_columns;
        }
        $db = $this->db;
        $types = array_merge(self::TEXT_TYPES, self::INTEGER_TYPES);
        $placeholders = implode(', ', array_fill(0, count($types), '%s'));
        $db->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema listing, no cacheable API.
        $rows = $db->get_results($db->prepare(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s AND DATA_TYPE IN ({$placeholders})",
            ...array_merge([$db->esc_like($db->base_prefix) . '%'], $types)
        ), ARRAY_A);
        if ($db->last_error !== '' || !is_array($rows)) {
            return null;
        }
        $core = array_values($db->tables('all'));
        $columns = [];
        foreach ($rows as $row) {
            $table = (string) ($row['t'] ?? '');
            $column = (string) ($row['c'] ?? '');
            if ($table === '' || $column === '' || in_array($table, $core, true)) {
                continue;
            }
            $columns[$table] = $columns[$table] ?? ['text' => [], 'ids' => []];
            if (in_array(strtolower((string) ($row['d'] ?? '')), self::TEXT_TYPES, true)) {
                $columns[$table]['text'][] = $column;
            } elseif (preg_match(self::MEDIA_COLUMN, $column) === 1) {
                $columns[$table]['ids'][] = $column;
            }
        }
        $this->plugin_columns = $columns;

        return $columns;
    }

    /**
     * The first column of a query's rows, or null when the database reported
     * an error: a lookup that failed never reads as "nothing uses it".
     *
     * @param string|null $query A prepared query (wpdb::prepare()).
     * @return array<int, string>|null
     */
    private function rows($query): ?array
    {
        // wpdb::prepare() returns nothing when its arguments do not match.
        if (!is_string($query) || $query === '') {
            return null;
        }
        $this->db->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller; reverse lookups have no cacheable API.
        $rows = $this->db->get_col($query);

        return $this->db->last_error === '' && is_array($rows) ? $rows : null;
    }

    /**
     * A query's single value: null when there is no row, false when the
     * database reported an error.
     *
     * @param string|null $query A prepared query (wpdb::prepare()).
     * @return string|false|null
     */
    private function value($query)
    {
        if (!is_string($query) || $query === '') {
            return false;
        }
        $this->db->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller; reverse lookups have no cacheable API.
        $value = $this->db->get_var($query);
        if ($this->db->last_error !== '') {
            return false;
        }

        return $value === null ? null : (string) $value;
    }

    /**
     * Whether a stored value (content, metadata, option) holds the ID: as a
     * whole number in its text, or as one of its values when it is
     * serialized ("i:5;" as a list position is not an ID). Unreadable data is
     * read as text.
     */
    private function stored_value_references(string $stored, int $id, int $depth = 0): bool
    {
        if ($depth > 20) {
            return true;
        }
        if (!is_serialized($stored)) {
            return $this->text_references($stored, $id);
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- Read-only inspection; objects stay incomplete (allowed_classes false), so no code runs.
        $data = @unserialize($stored, ['allowed_classes' => false]);
        if ($data === false && trim($stored) !== 'b:0;') {
            // Unreadable: the raw text decides, keys included (in doubt, kept).
            return $this->text_references($stored, $id);
        }

        return $this->data_references($data, $id, $depth + 1);
    }

    /**
     * Whether one of the values of $data (at any depth) holds the ID.
     *
     * @param mixed $data
     */
    private function data_references($data, int $id, int $depth): bool
    {
        if ($depth > 20) {
            return true;
        }
        if (is_object($data)) {
            $data = (array) $data;
        }
        if (is_array($data)) {
            foreach ($data as $item) {
                if ($this->data_references($item, $id, $depth + 1)) {
                    return true;
                }
            }
            return false;
        }
        if (is_int($data)) {
            return $data === $id;
        }
        if (is_string($data)) {
            return $this->stored_value_references($data, $id, $depth + 1);
        }

        return false;
    }

    /**
     * The ID as a whole number: "48213", image="48213", "id":48213, "7, 48213",
     * wp-image-48213, never part of another number, word, file name or
     * version ("148213", "a48213", "photo-48213.webp", "48213.2.0").
     */
    private function text_references(string $text, int $id): bool
    {
        return preg_match('/(?:(?<![\w.-])|(?<=wp-image-))' . $id . '(?!\d|\.\d)/', $text) === 1;
    }

    /** Neither uploaded nor reused by a Sorank write within the last hour. */
    private function old_enough(int $id): bool
    {
        $created = strtotime((string) get_post_field('post_date_gmt', $id) . ' UTC');
        $reused = (int) get_post_meta($id, self::USED_AT_META, true);
        $limit = time() - self::MIN_AGE;

        return $created !== false && $created <= $limit && $reused <= $limit;
    }

    /** The uploaded file (before WordPress scaled it down), when it exists. */
    private function original_file(int $id): ?string
    {
        $file = function_exists('wp_get_original_image_path') ? wp_get_original_image_path($id) : get_attached_file($id);
        if (!is_string($file) || $file === '' || !file_exists($file)) {
            return null;
        }

        return $file;
    }

    /**
     * @return array{0: string, 1: string} File name without extension, and extension.
     */
    private function split_name(string $file): array
    {
        $name = basename($file);
        $dot = strrpos($name, '.');
        if ($dot === false) {
            return [$name, ''];
        }

        return [substr($name, 0, $dot), substr($name, $dot + 1)];
    }
}
