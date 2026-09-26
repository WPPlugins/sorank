<?php
/**
 * Durable, per-site ownership for article creations. The unique source UUID
 * prevents two slow or repeated REST requests from inserting separate posts.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Sorank_Publication_Registry
{
    private const SCHEMA_VERSION = '1';
    private const VERSION_OPTION = 'sorank_publication_registry_version';

    /** @var \wpdb */
    private $db;
    private string $table;
    private ?string $locked_article_id = null;

    public function __construct($database = null)
    {
        global $wpdb;
        $this->db = $database ?? $wpdb;
        $this->table = $this->db->prefix . 'sorank_publications';
    }

    public function __destruct()
    {
        $this->release_lock();
    }

    /** Install per-blog tables on activation and after silent plugin updates. */
    public static function maybe_install(): void
    {
        if (get_option(self::VERSION_OPTION) === self::SCHEMA_VERSION) {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'sorank_publications';
        $charset_collate = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $sql = "CREATE TABLE {$table} (
article_id char(36) NOT NULL,
post_id bigint(20) unsigned NOT NULL DEFAULT 0,
state varchar(16) NOT NULL,
claim_token char(36) NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (article_id),
KEY state_updated (state,updated_at)
) {$charset_collate};";
        dbDelta($sql);

        // dbDelta does not report failures as WP_Error. Verify the table before
        // recording the version so the next request can retry an interrupted upgrade.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One schema check during install; caching could mask a failed creation.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($found === $table) {
            update_option(self::VERSION_OPTION, self::SCHEMA_VERSION, false);
        }
    }

    public static function uninstall(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'sorank_publications';
        // The prefix comes from WordPress and the name has a fixed suffix. No core API drops a plugin-owned table.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-time uninstall of the fixed plugin table.
        $wpdb->query("DROP TABLE IF EXISTS {$table}");
        delete_option(self::VERSION_OPTION);
    }

    /**
     * Claim one source article or return its completed post. The advisory lock
     * excludes a live writer; after a crash releases it, a token-checked UPDATE
     * takes over immediately.
     *
     * @return array{token: string|null, post_id: int, completed: bool}|\WP_Error
     */
    public function claim(string $article_id)
    {
        // MySQL releases this connection-scoped lock if PHP dies. Keep it for
        // the whole publish so a stale lease cannot start a second writer.
        $lock_name = $this->lock_name($article_id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Per-article advisory lock cannot be cached.
        $locked = $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 0)', $lock_name));
        if ((string) $locked !== '1') {
            return new \WP_Error('sorank_publish_in_progress', 'Publication is already processing.', ['status' => 503]);
        }
        $this->locked_article_id = $article_id;
        $token = wp_generate_uuid4();
        $now = gmdate('Y-m-d H:i:s');
        $inserted = $this->db->query($this->db->prepare(
            "INSERT IGNORE INTO {$this->table} (article_id,post_id,state,claim_token,updated_at) VALUES (%s,0,'processing',%s,%s)",
            $article_id,
            $token,
            $now
        ));
        if ($inserted === false) {
            return $this->storage_error();
        }
        if ($inserted === 1) {
            return ['token' => $token, 'post_id' => 0, 'completed' => false];
        }

        $row = $this->db->get_row($this->db->prepare(
            "SELECT post_id,state,claim_token,updated_at FROM {$this->table} WHERE article_id=%s",
            $article_id
        ), ARRAY_A);
        if (!is_array($row)) {
            return $this->storage_error();
        }
        $post_id = (int) $row['post_id'];
        if ($row['state'] === 'complete') {
            $this->release_lock();
            return ['token' => null, 'post_id' => $post_id, 'completed' => true];
        }

        $taken = $this->db->query($this->db->prepare(
            "UPDATE {$this->table} SET state='processing',claim_token=%s,updated_at=%s WHERE article_id=%s AND claim_token=%s AND state=%s",
            $token,
            $now,
            $article_id,
            (string) $row['claim_token'],
            (string) $row['state']
        ));
        if ($taken !== 1) {
            $this->release_lock();
            return new \WP_Error('sorank_publish_in_progress', 'Publication is already processing.', ['status' => 503]);
        }
        return ['token' => $token, 'post_id' => $post_id, 'completed' => false];
    }

    public function record_post(string $article_id, string $token, int $post_id): bool
    {
        $changed = $this->db->query($this->db->prepare(
            "UPDATE {$this->table} SET post_id=%d,updated_at=%s WHERE article_id=%s AND claim_token=%s AND state='processing' AND post_id=0",
            $post_id,
            gmdate('Y-m-d H:i:s'),
            $article_id,
            $token
        ));
        return $changed === 1;
    }

    public function complete(string $article_id, string $token, int $post_id): bool
    {
        $changed = $this->db->query($this->db->prepare(
            "UPDATE {$this->table} SET post_id=%d,state='complete',updated_at=%s WHERE article_id=%s AND claim_token=%s AND state='processing'",
            $post_id,
            gmdate('Y-m-d H:i:s'),
            $article_id,
            $token
        ));
        if ($changed === 1) {
            $this->release_lock();
            return true;
        }
        return false;
    }

    public function owns_claim(string $article_id, string $token): bool
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Must observe the current fencing token, not a cached row.
        $owner = $this->db->get_var($this->db->prepare(
            "SELECT claim_token FROM {$this->table} WHERE article_id=%s AND state='processing' AND IS_USED_LOCK(%s)=CONNECTION_ID()",
            $article_id,
            $this->lock_name($article_id)
        ));
        return is_string($owner) && hash_equals($owner, $token);
    }

    public function fail(string $article_id, string $token): void
    {
        $this->db->query($this->db->prepare(
            "UPDATE {$this->table} SET state='failed',updated_at=%s WHERE article_id=%s AND claim_token=%s AND state='processing'",
            gmdate('Y-m-d H:i:s'),
            $article_id,
            $token
        ));
        $this->release_lock();
    }

    private function release_lock(): void
    {
        if ($this->locked_article_id === null) {
            return;
        }
        $lock_name = $this->lock_name($this->locked_article_id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the owned connection-scoped advisory lock.
        $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        $this->locked_article_id = null;
    }

    private function lock_name(string $article_id): string
    {
        return 'sorank_' . sha1($this->table . ':' . $article_id);
    }

    private function storage_error(): \WP_Error
    {
        $this->release_lock();
        return new \WP_Error('sorank_publication_registry_error', 'Publication state is unavailable.', ['status' => 503]);
    }
}
