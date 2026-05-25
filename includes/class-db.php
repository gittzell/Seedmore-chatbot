<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class Seedmore_DB {

    private static $instance = null;

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql_conversations = "CREATE TABLE {$wpdb->prefix}seedmore_conversations (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id varchar(64) NOT NULL,
            thread_id varchar(128) DEFAULT NULL,
            user_ip varchar(64) DEFAULT NULL,
            user_role varchar(32) NOT NULL DEFAULT 'guest',
            started_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            message_count int(11) NOT NULL DEFAULT 0,
            status varchar(16) NOT NULL DEFAULT 'active',
            language varchar(10) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY session_id (session_id),
            KEY started_at (started_at),
            KEY status (status)
        ) $charset_collate;";

        $sql_messages = "CREATE TABLE {$wpdb->prefix}seedmore_messages (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            conversation_id bigint(20) UNSIGNED NOT NULL,
            role varchar(16) NOT NULL,
            content longtext NOT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY conversation_id (conversation_id)
        ) $charset_collate;";

        $sql_usage = "CREATE TABLE {$wpdb->prefix}seedmore_usage (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            provider varchar(32) NOT NULL DEFAULT '',
            model varchar(64) NOT NULL DEFAULT '',
            prompt_tokens int(11) NOT NULL DEFAULT 0,
            completion_tokens int(11) NOT NULL DEFAULT 0,
            cost_usd decimal(10,6) NOT NULL DEFAULT 0.000000,
            PRIMARY KEY (id),
            KEY created_at (created_at)
        ) $charset_collate;";

        $sql_knowledge = "CREATE TABLE {$wpdb->prefix}seedmore_knowledge (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            title varchar(255) NOT NULL DEFAULT '',
            filename varchar(255) NOT NULL DEFAULT '',
            mime_type varchar(64) NOT NULL DEFAULT '',
            file_size int(11) NOT NULL DEFAULT 0,
            content longtext NOT NULL DEFAULT '',
            status varchar(16) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY status (status)
        ) $charset_collate;";

        $sql_referrals = "CREATE TABLE {$wpdb->prefix}seedmore_referrals (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            reference_id varchar(20) NOT NULL DEFAULT '',
            session_id varchar(128) NOT NULL DEFAULT '',
            name varchar(255) NOT NULL DEFAULT '',
            email varchar(255) NOT NULL DEFAULT '',
            phone varchar(30) DEFAULT NULL,
            best_time varchar(20) DEFAULT NULL,
            situation longtext NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'new',
            admin_notes longtext DEFAULT NULL,
            submitted_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY session_id (session_id),
            KEY status (status),
            KEY submitted_at (submitted_at)
        ) $charset_collate;";

        $sql_referral_notes = "CREATE TABLE {$wpdb->prefix}seedmore_referral_notes (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            referral_id bigint(20) UNSIGNED NOT NULL,
            note longtext NOT NULL DEFAULT '',
            author varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY referral_id (referral_id)
        ) $charset_collate;";

        $sql_conversation_notes = "CREATE TABLE {$wpdb->prefix}seedmore_conversation_notes (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            conversation_id bigint(20) UNSIGNED NOT NULL,
            note longtext NOT NULL DEFAULT '',
            author varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY conversation_id (conversation_id)
        ) $charset_collate;";

        $sql_conversation_labels = "CREATE TABLE {$wpdb->prefix}seedmore_conversation_labels (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            conversation_id bigint(20) UNSIGNED NOT NULL,
            label varchar(100) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            UNIQUE KEY conv_label (conversation_id, label),
            KEY label (label)
        ) $charset_collate;";

        dbDelta( $sql_conversations );
        dbDelta( $sql_messages );
        dbDelta( $sql_usage );
        dbDelta( $sql_knowledge );
        dbDelta( $sql_referrals );
        dbDelta( $sql_referral_notes );
        dbDelta( $sql_conversation_notes );
        dbDelta( $sql_conversation_labels );
    }

    // ── Conversations ──────────────────────────────────────────

    public static function get_or_create_conversation( string $session_id ): ?array {
        global $wpdb;
        $table = $wpdb->prefix . 'seedmore_conversations';

        $row = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM $table WHERE session_id = %s LIMIT 1", $session_id ),
            ARRAY_A
        );
        if ( $row ) return $row;

        $ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? wp_hash( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
        $role = is_user_logged_in() ? ( wp_get_current_user()->roles[0] ?? 'subscriber' ) : 'guest';

        $wpdb->insert( $table, [
            'session_id' => $session_id,
            'user_ip'    => $ip,
            'user_role'  => $role,
            'started_at' => current_time( 'mysql' ),
            'updated_at' => current_time( 'mysql' ),
            'status'     => 'active',
        ] );

        $id = $wpdb->insert_id;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
    }

    public static function update_thread_id( int $conversation_id, string $thread_id ) {
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'seedmore_conversations',
            [ 'thread_id' => $thread_id, 'updated_at' => current_time( 'mysql' ) ],
            [ 'id' => $conversation_id ]
        );
    }

    public static function mark_urgent( int $conversation_id ) {
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'seedmore_conversations',
            [ 'status' => 'urgent', 'updated_at' => current_time( 'mysql' ) ],
            [ 'id' => $conversation_id ]
        );
    }

    public static function get_conversations( int $limit = 50, int $offset = 0 ): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}seedmore_conversations ORDER BY started_at DESC LIMIT %d OFFSET %d",
                $limit,
                $offset
            ),
            ARRAY_A
        ) ?: [];
    }

    public static function count_conversations(): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}seedmore_conversations" );
    }

    public static function get_conversation( int $id ): ?array {
        global $wpdb;
        $conv = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}seedmore_conversations WHERE id = %d", $id ),
            ARRAY_A
        );
        if ( ! $conv ) return null;
        $conv['messages']    = self::get_messages( $id );
        $conv['admin_notes'] = self::get_conversation_notes( $id );
        $existing_labels     = self::get_conversation_labels( $id );
        if ( empty( $existing_labels ) ) {
            $existing_labels = self::detect_labels_for_conversation( $id );
            if ( ! empty( $existing_labels ) ) {
                self::save_conversation_labels( $id, $existing_labels );
            }
        }
        $conv['labels'] = $existing_labels;
        if ( ! empty( $conv['session_id'] ) ) {
            $ref = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT reference_id FROM {$wpdb->prefix}seedmore_referrals WHERE session_id = %s LIMIT 1",
                    $conv['session_id']
                ),
                ARRAY_A
            );
            $conv['reference_id'] = $ref ? $ref['reference_id'] : '';
        } else {
            $conv['reference_id'] = '';
        }
        return $conv;
    }

    public static function search_conversations_by_content( string $query, int $limit = 100 ): array {
        global $wpdb;
        $ct   = $wpdb->prefix . 'seedmore_conversations';
        $mt   = $wpdb->prefix . 'seedmore_messages';
        $like = '%' . $wpdb->esc_like( $query ) . '%';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT c.id
                 FROM $ct c
                 JOIN $mt m ON m.conversation_id = c.id
                 WHERE m.content LIKE %s
                 ORDER BY c.started_at DESC
                 LIMIT %d",
                $like,
                $limit
            )
        );

        if ( empty( $ids ) ) return [];

        $ids_in = implode( ',', array_map( 'intval', $ids ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $convs = $wpdb->get_results(
            "SELECT * FROM $ct WHERE id IN ($ids_in) ORDER BY started_at DESC",
            ARRAY_A
        ) ?: [];

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $first_rows = $wpdb->get_results(
            "SELECT m.conversation_id, m.content
             FROM $mt m
             INNER JOIN (SELECT conversation_id, MIN(id) AS min_id FROM $mt WHERE conversation_id IN ($ids_in) AND role='user' GROUP BY conversation_id) t
             ON m.id = t.min_id",
            ARRAY_A
        ) ?: [];

        $last_rows = $wpdb->get_results(
            "SELECT m.conversation_id, m.content
             FROM $mt m
             INNER JOIN (SELECT conversation_id, MAX(id) AS max_id FROM $mt WHERE conversation_id IN ($ids_in) AND role='assistant' GROUP BY conversation_id) t
             ON m.id = t.max_id",
            ARRAY_A
        ) ?: [];

        $match_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT m.conversation_id, m.content
                 FROM $mt m
                 INNER JOIN (SELECT conversation_id, MIN(id) AS min_id FROM $mt WHERE conversation_id IN ($ids_in) AND content LIKE %s GROUP BY conversation_id) t
                 ON m.id = t.min_id",
                $like
            ),
            ARRAY_A
        ) ?: [];
        // phpcs:enable

        $first_map   = array_column( $first_rows, 'content', 'conversation_id' );
        $last_map    = array_column( $last_rows,  'content', 'conversation_id' );
        $snippet_map = array_column( $match_rows, 'content', 'conversation_id' );

        $session_ids = array_filter( array_column( $convs, 'session_id' ) );
        $ref_map     = [];
        if ( ! empty( $session_ids ) ) {
            $ph   = implode( ',', array_fill( 0, count( $session_ids ), '%s' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $refs = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT session_id, reference_id FROM {$wpdb->prefix}seedmore_referrals WHERE session_id IN ($ph)",
                    ...$session_ids
                ),
                ARRAY_A
            ) ?: [];
            $ref_map = array_column( $refs, 'reference_id', 'session_id' );
        }

        foreach ( $convs as &$conv ) {
            $conv['preview_first'] = $first_map[ $conv['id'] ] ?? '';
            $conv['preview_last']  = $last_map[ $conv['id'] ]  ?? '';
            $conv['match_content'] = $snippet_map[ $conv['id'] ] ?? '';
            $conv['reference_id']  = $ref_map[ $conv['session_id'] ] ?? '';
        }
        unset( $conv );

        return $convs;
    }

    public static function get_conversations_with_previews( int $limit = 0, int $offset = 0 ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'seedmore_conversations';
        if ( $limit > 0 ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $sql = $wpdb->prepare( "SELECT * FROM $table ORDER BY started_at DESC LIMIT %d OFFSET %d", $limit, $offset );
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $sql = "SELECT * FROM $table ORDER BY started_at DESC";
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $convs = $wpdb->get_results( $sql, ARRAY_A ) ?: [];

        if ( empty( $convs ) ) return [];

        $ids    = array_column( $convs, 'id' );
        $ids_in = implode( ',', array_map( 'intval', $ids ) );
        $mt     = $wpdb->prefix . 'seedmore_messages';

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $first_rows = $wpdb->get_results(
            "SELECT m.conversation_id, m.content
             FROM $mt m
             INNER JOIN (SELECT conversation_id, MIN(id) AS min_id FROM $mt WHERE conversation_id IN ($ids_in) AND role='user' GROUP BY conversation_id) t
             ON m.id = t.min_id",
            ARRAY_A
        ) ?: [];

        $last_rows = $wpdb->get_results(
            "SELECT m.conversation_id, m.content
             FROM $mt m
             INNER JOIN (SELECT conversation_id, MAX(id) AS max_id FROM $mt WHERE conversation_id IN ($ids_in) AND role='assistant' GROUP BY conversation_id) t
             ON m.id = t.max_id",
            ARRAY_A
        ) ?: [];
        // phpcs:enable

        $first_map = array_column( $first_rows, 'content', 'conversation_id' );
        $last_map  = array_column( $last_rows,  'content', 'conversation_id' );

        $session_ids = array_filter( array_column( $convs, 'session_id' ) );
        $ref_map = [];
        if ( ! empty( $session_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $session_ids ), '%s' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $refs = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT session_id, reference_id FROM {$wpdb->prefix}seedmore_referrals WHERE session_id IN ($placeholders)",
                    ...$session_ids
                ),
                ARRAY_A
            ) ?: [];
            $ref_map = array_column( $refs, 'reference_id', 'session_id' );
        }

        foreach ( $convs as &$conv ) {
            $conv['preview_first'] = $first_map[ $conv['id'] ] ?? '';
            $conv['preview_last']  = $last_map[ $conv['id'] ] ?? '';
            $conv['reference_id']  = $ref_map[ $conv['session_id'] ] ?? '';
        }

        return $convs;
    }

    public static function delete_conversation( int $id ) {
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'seedmore_messages',      [ 'conversation_id' => $id ] );
        $wpdb->delete( $wpdb->prefix . 'seedmore_conversations', [ 'id' => $id ] );
    }

    public static function delete_old_conversations( int $days = 90 ) {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}seedmore_conversations WHERE updated_at < %s",
                $cutoff
            )
        );
        foreach ( $ids as $id ) {
            self::delete_conversation( (int) $id );
        }
    }

    /**
     * Archive all conversations grouped by month into individual JSON files.
     * Conversations are NOT removed from the database.
     * Returns an array of [ 'YYYY-MM' => count ] for every month written.
     */
    public static function archive_by_month(): array {
        global $wpdb;

        $upload_dir = wp_upload_dir();
        $dir        = $upload_dir['basedir'] . '/seedmore/archives';
        wp_mkdir_p( $dir );

        $htaccess = $dir . '/.htaccess';
        if ( ! file_exists( $htaccess ) ) {
            file_put_contents( $htaccess, "deny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        }

        $ct   = $wpdb->prefix . 'seedmore_conversations';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $months = $wpdb->get_col( "SELECT DISTINCT DATE_FORMAT(started_at, '%Y-%m') FROM {$ct} ORDER BY 1 ASC" );
        if ( empty( $months ) ) {
            return [];
        }

        $written = [];
        foreach ( $months as $ym ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$ct} WHERE DATE_FORMAT(started_at, '%%Y-%%m') = %s ORDER BY started_at ASC",
                    $ym
                ),
                ARRAY_A
            );
            if ( empty( $rows ) ) continue;

            foreach ( $rows as &$conv ) {
                $conv['messages'] = self::get_messages( (int) $conv['id'] );
            }
            unset( $conv );

            $payload = [
                'archived_at'        => gmdate( 'c' ),
                'month'              => $ym,
                'plugin_version'     => defined( 'SEEDMORE_VERSION' ) ? SEEDMORE_VERSION : '',
                'conversation_count' => count( $rows ),
                'conversations'      => $rows,
            ];

            $filepath = $dir . '/archive-' . $ym . '.json';
            $result   = file_put_contents( $filepath, wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
            if ( false !== $result ) {
                $written[ $ym ] = count( $rows );
            }
        }

        return $written;
    }

    /**
     * Archive a single month's conversations to a JSON file.
     * Used by the automated monthly cron job.
     * Returns the number of conversations archived, or false on failure.
     */
    public static function archive_previous_month( string $year_month ): int|false {
        global $wpdb;

        if ( ! preg_match( '/^\d{4}-\d{2}$/', $year_month ) ) {
            return false;
        }

        $upload_dir = wp_upload_dir();
        $dir        = $upload_dir['basedir'] . '/seedmore/archives';
        wp_mkdir_p( $dir );

        $htaccess = $dir . '/.htaccess';
        if ( ! file_exists( $htaccess ) ) {
            file_put_contents( $htaccess, "deny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        }

        $ct = $wpdb->prefix . 'seedmore_conversations';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$ct} WHERE DATE_FORMAT(started_at, '%%Y-%%m') = %s ORDER BY started_at ASC",
                $year_month
            ),
            ARRAY_A
        );

        if ( empty( $rows ) ) {
            return 0;
        }

        foreach ( $rows as &$conv ) {
            $conv['messages'] = self::get_messages( (int) $conv['id'] );
        }
        unset( $conv );

        $payload = [
            'archived_at'        => gmdate( 'c' ),
            'month'              => $year_month,
            'plugin_version'     => defined( 'SEEDMORE_VERSION' ) ? SEEDMORE_VERSION : '',
            'conversation_count' => count( $rows ),
            'conversations'      => $rows,
        ];

        $filepath = $dir . '/archive-' . $year_month . '.json';
        $result   = file_put_contents( $filepath, wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

        return $result !== false ? count( $rows ) : false;
    }

    // ── Messages ───────────────────────────────────────────────

    public static function save_message( int $conversation_id, string $role, string $content ) {
        global $wpdb;
        $content = self::redact_names( $content );

        $wpdb->insert(
            $wpdb->prefix . 'seedmore_messages',
            [
                'conversation_id' => $conversation_id,
                'role'            => $role,
                'content'         => $content,
                'created_at'      => current_time( 'mysql' ),
            ]
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->prefix}seedmore_conversations SET message_count = message_count + 1, updated_at = %s WHERE id = %d",
                current_time( 'mysql' ),
                $conversation_id
            )
        );
    }

    public static function get_messages( int $conversation_id ): array {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}seedmore_messages WHERE conversation_id = %d ORDER BY created_at ASC",
                $conversation_id
            ),
            ARRAY_A
        ) ?: [];
    }

    // ── Export ─────────────────────────────────────────────────

    public static function get_export_data( string $start, string $end ): array {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT c.id AS conversation_id, c.started_at, c.status, c.language,
                        m.role, m.content, m.created_at AS message_at
                 FROM {$wpdb->prefix}seedmore_conversations c
                 JOIN {$wpdb->prefix}seedmore_messages m ON m.conversation_id = c.id
                 WHERE c.started_at BETWEEN %s AND %s
                 ORDER BY c.id ASC, m.created_at ASC",
                $start,
                $end
            ),
            ARRAY_A
        ) ?: [];
    }

    // ── Usage ──────────────────────────────────────────────────

    public static function log_usage( string $provider, string $model, int $prompt_tokens, int $completion_tokens, float $cost_usd ) {
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'seedmore_usage',
            [
                'created_at'        => current_time( 'mysql' ),
                'provider'          => $provider,
                'model'             => $model,
                'prompt_tokens'     => $prompt_tokens,
                'completion_tokens' => $completion_tokens,
                'cost_usd'          => $cost_usd,
            ]
        );
    }

    public static function get_usage_by_day( int $days = 7 ): array {
        global $wpdb;
        $from = gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DATE(created_at) AS date,
                        SUM(prompt_tokens) AS prompt_tokens,
                        SUM(completion_tokens) AS completion_tokens,
                        SUM(prompt_tokens + completion_tokens) AS total_tokens,
                        SUM(cost_usd) AS cost_usd,
                        COUNT(*) AS queries
                 FROM {$wpdb->prefix}seedmore_usage
                 WHERE DATE(created_at) >= %s
                 GROUP BY DATE(created_at)
                 ORDER BY date ASC",
                $from
            ),
            ARRAY_A
        ) ?: [];
    }

    public static function get_usage_by_month( int $months = 6 ): array {
        global $wpdb;
        $from = gmdate( 'Y-m-01', strtotime( "-{$months} months" ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DATE_FORMAT(created_at, '%%Y-%%m') AS month,
                        SUM(prompt_tokens) AS prompt_tokens,
                        SUM(completion_tokens) AS completion_tokens,
                        SUM(prompt_tokens + completion_tokens) AS total_tokens,
                        SUM(cost_usd) AS cost_usd,
                        COUNT(*) AS queries
                 FROM {$wpdb->prefix}seedmore_usage
                 WHERE DATE(created_at) >= %s
                 GROUP BY month
                 ORDER BY month ASC",
                $from
            ),
            ARRAY_A
        ) ?: [];
    }

    // ── Knowledge Base ─────────────────────────────────────────

    public static function save_knowledge( string $title, string $filename, string $mime_type, int $file_size, string $content ): int {
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'seedmore_knowledge',
            [
                'title'      => $title,
                'filename'   => $filename,
                'mime_type'  => $mime_type,
                'file_size'  => $file_size,
                'content'    => $content,
                'status'     => 'active',
                'created_at' => current_time( 'mysql' ),
            ]
        );
        return (int) $wpdb->insert_id;
    }

    public static function get_knowledge_docs(): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return $wpdb->get_results(
            "SELECT id, title, filename, mime_type, file_size, status, created_at, LENGTH(content) AS char_count
             FROM {$wpdb->prefix}seedmore_knowledge
             ORDER BY created_at DESC",
            ARRAY_A
        ) ?: [];
    }

    public static function get_active_knowledge(): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return $wpdb->get_results(
            "SELECT title, content FROM {$wpdb->prefix}seedmore_knowledge WHERE status = 'active' ORDER BY id ASC",
            ARRAY_A
        ) ?: [];
    }

    public static function delete_knowledge( int $id ) {
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'seedmore_knowledge', [ 'id' => $id ] );
    }

    // ── Import ─────────────────────────────────────────────────

    public static function import_conversation( array $data ): int {
        global $wpdb;

        $started_at = ! empty( $data['started_at'] ) ? sanitize_text_field( $data['started_at'] ) : current_time( 'mysql' );
        $status     = in_array( $data['status'] ?? '', [ 'active', 'urgent' ], true ) ? $data['status'] : 'active';
        $messages   = is_array( $data['messages'] ?? null ) ? $data['messages'] : [];

        // Build a stable fingerprint so duplicate imports are rejected.
        $fingerprint_parts = [ $started_at ];
        foreach ( $messages as $m ) {
            $fingerprint_parts[] = ( $m['role'] ?? '' ) . ':' . ( $m['content'] ?? '' );
        }
        $session_id = 'import_' . md5( implode( '|', $fingerprint_parts ) );

        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}seedmore_conversations WHERE session_id = %s LIMIT 1",
                $session_id
            )
        );
        if ( $existing ) {
            return (int) $existing;
        }

        $last_ts = $started_at;
        foreach ( $messages as $m ) {
            $ts = $m['created_at'] ?? '';
            if ( $ts && $ts > $last_ts ) {
                $last_ts = $ts;
            }
        }
        if ( ! empty( $data['updated_at'] ) && $data['updated_at'] > $last_ts ) {
            $last_ts = sanitize_text_field( $data['updated_at'] );
        }

        $wpdb->insert(
            $wpdb->prefix . 'seedmore_conversations',
            [
                'session_id'    => $session_id,
                'user_ip'       => '',
                'user_role'     => 'guest',
                'started_at'    => $started_at,
                'updated_at'    => $last_ts,
                'message_count' => count( $messages ),
                'status'        => $status,
            ]
        );
        $conv_id = (int) $wpdb->insert_id;

        foreach ( $messages as $msg ) {
            $role    = in_array( $msg['role'] ?? '', [ 'user', 'assistant' ], true ) ? $msg['role'] : 'user';
            $content = sanitize_textarea_field( $msg['content'] ?? '' );
            $ts      = ! empty( $msg['created_at'] ) ? sanitize_text_field( $msg['created_at'] ) : $started_at;

            if ( empty( $content ) ) continue;

            $wpdb->insert(
                $wpdb->prefix . 'seedmore_messages',
                [
                    'conversation_id' => $conv_id,
                    'role'            => $role,
                    'content'         => $content,
                    'created_at'      => $ts,
                ]
            );
        }

        return $conv_id;
    }

    // ── Monthly Summary ────────────────────────────────────────

    public static function get_available_months(): array {
        global $wpdb;
        $ct   = $wpdb->prefix . 'seedmore_conversations';
        $rows = $wpdb->get_col(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            "SELECT DISTINCT DATE_FORMAT(started_at, '%Y-%m') AS ym
             FROM {$ct}
             ORDER BY ym DESC"
        );
        return $rows ?: [];
    }

    public static function get_monthly_conversation_stats( string $year_month = '' ): array {
        global $wpdb;
        if ( empty( $year_month ) ) {
            $year_month = gmdate( 'Y-m' );
        }
        $ct = $wpdb->prefix . 'seedmore_conversations';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $stats = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS total_conversations,
                        ROUND(AVG(message_count), 1) AS avg_messages,
                        SUM(CASE WHEN status = 'urgent' THEN 1 ELSE 0 END) AS urgent_count
                 FROM $ct
                 WHERE DATE_FORMAT(started_at, '%%Y-%%m') = %s",
                $year_month
            ),
            ARRAY_A
        );

        if ( ! $stats || (int) $stats['total_conversations'] === 0 ) {
            return [
                'total_conversations'     => 0,
                'avg_messages'            => 0,
                'median_duration_seconds' => 0,
                'urgent_count'            => 0,
            ];
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $durations = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT TIMESTAMPDIFF(SECOND, started_at, updated_at)
                 FROM $ct
                 WHERE DATE_FORMAT(started_at, '%%Y-%%m') = %s
                 ORDER BY TIMESTAMPDIFF(SECOND, started_at, updated_at)",
                $year_month
            )
        );

        $n      = count( $durations );
        $median = 0;
        if ( $n > 0 ) {
            sort( $durations, SORT_NUMERIC );
            $mid    = (int) floor( $n / 2 );
            $median = ( $n % 2 === 0 )
                ? ( (int) $durations[ $mid - 1 ] + (int) $durations[ $mid ] ) / 2
                : (int) $durations[ $mid ];
        }

        $stats['median_duration_seconds'] = $median;
        return $stats;
    }

    public static function get_monthly_top_keywords( string $year_month = '', int $limit = 8 ): array {
        global $wpdb;
        if ( empty( $year_month ) ) {
            $year_month = gmdate( 'Y-m' );
        }
        $ct = $wpdb->prefix . 'seedmore_conversations';
        $mt = $wpdb->prefix . 'seedmore_messages';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $messages = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT m.content
                 FROM $mt m
                 JOIN $ct c ON m.conversation_id = c.id
                 WHERE m.role = 'user'
                 AND DATE_FORMAT(c.started_at, '%%Y-%%m') = %s",
                $year_month
            )
        );

        if ( empty( $messages ) ) return [];

        $topic_map = [
            'Suspension'              => [ 'suspend', 'suspension', 'suspended', 'out-of-school', 'oss', 'in-school', 'iss' ],
            'Expulsion'               => [ 'expel', 'expulsion', 'expelled', 'tribunal', 'alternative school' ],
            'IEP / Special Education' => [ 'iep', 'special education', 'individualized education', 'disability', 'learning disability', 'special needs' ],
            '504 Plan'                => [ '504', '504 plan', 'accommodation', 'modifications' ],
            'Manifestation Review'    => [ 'manifestation', 'mdr', 'manifestation determination' ],
            'Discipline / Hearing'    => [ 'hearing', 'appeal', 'due process', 'discipline', 'school board' ],
            'Rights / Legal'          => [ 'rights', 'legal', 'law', 'entitled', 'required', 'violation' ],
            'Contact / Advocacy'      => [ 'georgia appleseed', 'appleseed', 'attorney', 'lawyer', 'advocate' ],
            'DFCS / Foster Care'      => [ 'dfcs', 'foster', 'foster care', 'custody', 'guardian' ],
            'Bullying / Safety'       => [ 'bully', 'bullying', 'harass', 'harassment', 'threat', 'fight', 'safety' ],
            'Grades / Academics'      => [ 'grade', 'grades', 'academic', 'teacher', 'principal', 'credit' ],
        ];

        $all_text = strtolower( implode( ' ', $messages ) );
        $counts   = [];

        foreach ( $topic_map as $topic => $keywords ) {
            $count = 0;
            foreach ( $keywords as $kw ) {
                $count += substr_count( $all_text, $kw );
            }
            if ( $count > 0 ) {
                $counts[ $topic ] = $count;
            }
        }

        arsort( $counts );
        return array_slice( $counts, 0, $limit, true );
    }

    public static function get_monthly_response_type_stats( string $year_month = '' ): array {
        global $wpdb;
        if ( empty( $year_month ) ) {
            $year_month = gmdate( 'Y-m' );
        }
        $ct = $wpdb->prefix . 'seedmore_conversations';
        $mt = $wpdb->prefix . 'seedmore_messages';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $messages = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT m.content
                 FROM $mt m
                 JOIN $ct c ON m.conversation_id = c.id
                 WHERE m.role = 'assistant'
                 AND DATE_FORMAT(c.started_at, '%%Y-%%m') = %s",
                $year_month
            )
        );

        if ( empty( $messages ) ) return [];

        $types = [
            'Step-by-step guides' => 0,
            'Sample letters'      => 0,
            'Rights explanations' => 0,
            'Contact referrals'   => 0,
            'IEP / 504 guidance'  => 0,
            'Resource overviews'  => 0,
        ];

        foreach ( $messages as $msg ) {
            $msg = (string) $msg;
            if ( preg_match( '/\b(step\s*1|1\.\s|first[,:]\s)/i', $msg ) ) {
                $types['Step-by-step guides']++;
            }
            if ( preg_match( '/\b(dear\s|sincerely|to whom it may concern|\[your name\]|\[date\]|sample letter|template letter)/i', $msg ) ) {
                $types['Sample letters']++;
            }
            if ( preg_match( '/\b(right to|entitled to|required by law|under (the |federal |state |georgia )law|legally required|IDEA|FAPE)/i', $msg ) ) {
                $types['Rights explanations']++;
            }
            if ( preg_match( '/\b(georgia appleseed|678.336|contact us|reach out|call us|attorney|legal advocate)/i', $msg ) ) {
                $types['Contact referrals']++;
            }
            if ( preg_match( '/\b(IEP|504 plan|special education|manifestation determination|individualized education)/i', $msg ) ) {
                $types['IEP / 504 guidance']++;
            }
            if ( preg_match( '/\b(resource|guide|document|form|checklist|handbook|policy)/i', $msg ) ) {
                $types['Resource overviews']++;
            }
        }

        arsort( $types );
        return array_filter( $types );
    }

    // ── Yearly Summary ─────────────────────────────────────────

    public static function get_available_years(): array {
        global $wpdb;
        $ct   = $wpdb->prefix . 'seedmore_conversations';
        $rows = $wpdb->get_col(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            "SELECT DISTINCT YEAR(started_at) AS yr
             FROM {$ct}
             ORDER BY yr DESC"
        );
        return $rows ?: [];
    }

    public static function get_yearly_conversation_stats( string $year ): array {
        global $wpdb;
        if ( empty( $year ) ) {
            $year = gmdate( 'Y' );
        }
        $ct = $wpdb->prefix . 'seedmore_conversations';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $stats = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS total_conversations,
                        ROUND(AVG(message_count), 1) AS avg_messages,
                        SUM(CASE WHEN status = 'urgent' THEN 1 ELSE 0 END) AS urgent_count
                 FROM $ct
                 WHERE YEAR(started_at) = %s",
                $year
            ),
            ARRAY_A
        );

        if ( ! $stats || (int) $stats['total_conversations'] === 0 ) {
            return [
                'total_conversations'     => 0,
                'avg_messages'            => 0,
                'median_duration_seconds' => 0,
                'urgent_count'            => 0,
                'peak_month'              => '',
            ];
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $durations = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT TIMESTAMPDIFF(SECOND, started_at, updated_at)
                 FROM $ct
                 WHERE YEAR(started_at) = %s
                 ORDER BY TIMESTAMPDIFF(SECOND, started_at, updated_at)",
                $year
            )
        );

        $n      = count( $durations );
        $median = 0;
        if ( $n > 0 ) {
            sort( $durations, SORT_NUMERIC );
            $mid    = (int) floor( $n / 2 );
            $median = ( $n % 2 === 0 )
                ? ( (int) $durations[ $mid - 1 ] + (int) $durations[ $mid ] ) / 2
                : (int) $durations[ $mid ];
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $peak = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT DATE_FORMAT(started_at, '%%Y-%%m') AS ym, COUNT(*) AS cnt
                 FROM $ct
                 WHERE YEAR(started_at) = %s
                 GROUP BY ym
                 ORDER BY cnt DESC
                 LIMIT 1",
                $year
            ),
            ARRAY_A
        );

        $stats['median_duration_seconds'] = $median;
        $stats['peak_month']              = $peak ? $peak['ym'] : '';
        return $stats;
    }

    public static function get_yearly_monthly_breakdown( string $year ): array {
        global $wpdb;
        if ( empty( $year ) ) {
            $year = gmdate( 'Y' );
        }
        $ct = $wpdb->prefix . 'seedmore_conversations';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DATE_FORMAT(started_at, '%%m') AS mon, COUNT(*) AS cnt
                 FROM $ct
                 WHERE YEAR(started_at) = %s
                 GROUP BY mon
                 ORDER BY mon",
                $year
            ),
            ARRAY_A
        );

        $breakdown = [];
        for ( $m = 1; $m <= 12; $m++ ) {
            $breakdown[ str_pad( $m, 2, '0', STR_PAD_LEFT ) ] = 0;
        }
        foreach ( $rows as $row ) {
            $breakdown[ $row['mon'] ] = (int) $row['cnt'];
        }
        return $breakdown;
    }

    public static function get_yearly_top_keywords( string $year = '', int $limit = 8 ): array {
        global $wpdb;
        if ( empty( $year ) ) {
            $year = gmdate( 'Y' );
        }
        $ct = $wpdb->prefix . 'seedmore_conversations';
        $mt = $wpdb->prefix . 'seedmore_messages';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $messages = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT m.content
                 FROM $mt m
                 JOIN $ct c ON m.conversation_id = c.id
                 WHERE m.role = 'user'
                 AND YEAR(c.started_at) = %s",
                $year
            )
        );

        if ( empty( $messages ) ) return [];

        $topic_map = [
            'Suspension'              => [ 'suspend', 'suspension', 'suspended', 'out-of-school', 'oss', 'in-school', 'iss' ],
            'Expulsion'               => [ 'expel', 'expulsion', 'expelled', 'tribunal', 'alternative school' ],
            'IEP / Special Education' => [ 'iep', 'special education', 'individualized education', 'disability', 'learning disability', 'special needs' ],
            '504 Plan'                => [ '504', '504 plan', 'accommodation', 'modifications' ],
            'Manifestation Review'    => [ 'manifestation', 'mdr', 'manifestation determination' ],
            'Discipline / Hearing'    => [ 'hearing', 'appeal', 'due process', 'discipline', 'school board' ],
            'Rights / Legal'          => [ 'rights', 'legal', 'law', 'entitled', 'required', 'violation' ],
            'Contact / Advocacy'      => [ 'georgia appleseed', 'appleseed', 'attorney', 'lawyer', 'advocate' ],
            'DFCS / Foster Care'      => [ 'dfcs', 'foster', 'foster care', 'custody', 'guardian' ],
            'Bullying / Safety'       => [ 'bully', 'bullying', 'harass', 'harassment', 'threat', 'fight', 'safety' ],
            'Grades / Academics'      => [ 'grade', 'grades', 'academic', 'teacher', 'principal', 'credit' ],
        ];

        $all_text = strtolower( implode( ' ', $messages ) );
        $counts   = [];

        foreach ( $topic_map as $topic => $keywords ) {
            $count = 0;
            foreach ( $keywords as $kw ) {
                $count += substr_count( $all_text, $kw );
            }
            if ( $count > 0 ) {
                $counts[ $topic ] = $count;
            }
        }

        arsort( $counts );
        return array_slice( $counts, 0, $limit, true );
    }

    public static function get_yearly_cost( string $year ): float {
        global $wpdb;
        if ( empty( $year ) ) {
            $year = gmdate( 'Y' );
        }
        $ut = $wpdb->prefix . 'seedmore_usage';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $cost = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT SUM(cost_usd) FROM $ut WHERE YEAR(created_at) = %s",
                $year
            )
        );
        return (float) ( $cost ?? 0 );
    }

    public static function get_yearly_referral_count( string $year ): int {
        global $wpdb;
        if ( empty( $year ) ) {
            $year = gmdate( 'Y' );
        }
        $rt = $wpdb->prefix . 'seedmore_referrals';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $rt WHERE YEAR(submitted_at) = %s",
                $year
            )
        );
        return (int) ( $count ?? 0 );
    }

    // ── Peak Hours ─────────────────────────────────────────────

    public static function get_monthly_hourly_breakdown( string $year_month ): array {
        global $wpdb;
        if ( empty( $year_month ) ) {
            $year_month = gmdate( 'Y-m' );
        }
        $ct = $wpdb->prefix . 'seedmore_conversations';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT HOUR(started_at) AS hr, COUNT(*) AS cnt
                 FROM $ct
                 WHERE DATE_FORMAT(started_at, '%%Y-%%m') = %s
                 GROUP BY hr
                 ORDER BY hr",
                $year_month
            ),
            ARRAY_A
        );

        $breakdown = array_fill( 0, 24, 0 );
        foreach ( $rows as $row ) {
            $breakdown[ (int) $row['hr'] ] = (int) $row['cnt'];
        }
        return $breakdown;
    }

    public static function get_monthly_dow_breakdown( string $year_month ): array {
        global $wpdb;
        if ( empty( $year_month ) ) {
            $year_month = gmdate( 'Y-m' );
        }
        $ct = $wpdb->prefix . 'seedmore_conversations';

        // DAYOFWEEK(): 1=Sunday … 7=Saturday
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DAYOFWEEK(started_at) AS dow, COUNT(*) AS cnt
                 FROM $ct
                 WHERE DATE_FORMAT(started_at, '%%Y-%%m') = %s
                 GROUP BY dow
                 ORDER BY dow",
                $year_month
            ),
            ARRAY_A
        );

        $raw = [];
        foreach ( $rows as $row ) {
            $raw[ (int) $row['dow'] ] = (int) $row['cnt'];
        }

        // Return Mon–Sun order (MySQL DOW: 2=Mon … 7=Sat, 1=Sun)
        $order = [ 2 => 'Mon', 3 => 'Tue', 4 => 'Wed', 5 => 'Thu', 6 => 'Fri', 7 => 'Sat', 1 => 'Sun' ];
        $breakdown = [];
        foreach ( $order as $dow => $label ) {
            $breakdown[ $label ] = $raw[ $dow ] ?? 0;
        }
        return $breakdown;
    }

    // ── Referrals ──────────────────────────────────────────────

    public static function insert_referral( array $data ): string {
        global $wpdb;
        $table = $wpdb->prefix . 'seedmore_referrals';

        $wpdb->insert( $table, [
            'session_id'   => sanitize_text_field( $data['session_id'] ?? '' ),
            'name'         => sanitize_text_field( $data['name'] ?? '' ),
            'email'        => sanitize_email( $data['email'] ?? '' ),
            'phone'        => sanitize_text_field( $data['phone'] ?? '' ),
            'best_time'    => sanitize_key( $data['best_time'] ?? '' ),
            'situation'    => sanitize_textarea_field( $data['situation'] ?? '' ),
            'status'       => 'new',
            'submitted_at' => current_time( 'mysql' ),
        ] );

        $id           = (int) $wpdb->insert_id;
        $reference_id = 'GA-' . gmdate( 'Y' ) . '-' . str_pad( $id, 5, '0', STR_PAD_LEFT );

        $wpdb->update( $table, [ 'reference_id' => $reference_id ], [ 'id' => $id ] );

        return $reference_id;
    }

    public static function get_referrals( int $limit = 20, int $offset = 0 ): array {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}seedmore_referrals ORDER BY submitted_at DESC LIMIT %d OFFSET %d",
                $limit,
                $offset
            ),
            ARRAY_A
        ) ?: [];
    }

    public static function count_referrals(): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}seedmore_referrals" );
    }

    public static function delete_referral( int $id ) {
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'seedmore_referral_notes', [ 'referral_id' => $id ] );
        $wpdb->delete( $wpdb->prefix . 'seedmore_referrals',      [ 'id' => $id ] );
    }

    public static function update_referral( int $id, array $data ) {
        global $wpdb;
        $allowed = [ 'status', 'admin_notes' ];
        $update  = [];
        foreach ( $allowed as $key ) {
            if ( array_key_exists( $key, $data ) ) {
                $update[ $key ] = sanitize_textarea_field( $data[ $key ] );
            }
        }
        if ( ! empty( $update ) ) {
            $wpdb->update( $wpdb->prefix . 'seedmore_referrals', $update, [ 'id' => $id ] );
        }
    }

    public static function label_topic_map(): array {
        return [
            'Suspension'              => [ 'suspend', 'suspension', 'suspended', 'out-of-school', 'oss', 'in-school', 'iss' ],
            'Expulsion'               => [ 'expel', 'expulsion', 'expelled', 'tribunal', 'alternative school' ],
            'IEP / Special Education' => [ 'iep', 'special education', 'individualized education', 'disability', 'learning disability', 'special needs' ],
            '504 Plan'                => [ '504', '504 plan', 'accommodation', 'modifications' ],
            'Manifestation Review'    => [ 'manifestation', 'mdr', 'manifestation determination' ],
            'Discipline / Hearing'    => [ 'hearing', 'appeal', 'due process', 'discipline', 'school board' ],
            'Rights / Legal'          => [ 'rights', 'legal', 'law', 'entitled', 'required', 'violation' ],
            'Contact / Advocacy'      => [ 'georgia appleseed', 'appleseed', 'attorney', 'lawyer', 'advocate' ],
            'DFCS / Foster Care'      => [ 'dfcs', 'foster', 'foster care', 'custody', 'guardian' ],
            'Bullying / Safety'       => [ 'bully', 'bullying', 'harass', 'harassment', 'threat', 'fight', 'safety' ],
            'Grades / Academics'      => [ 'grade', 'grades', 'academic', 'teacher', 'principal', 'credit' ],
        ];
    }

    public static function detect_labels_for_conversation( int $conversation_id ): array {
        $messages = self::get_messages( $conversation_id );
        if ( empty( $messages ) ) return [];
        $all_text = strtolower( implode( ' ', array_column( $messages, 'content' ) ) );
        $scores   = [];
        foreach ( self::label_topic_map() as $label => $keywords ) {
            $score = 0;
            foreach ( $keywords as $kw ) {
                $score += substr_count( $all_text, $kw );
            }
            if ( $score > 0 ) $scores[ $label ] = $score;
        }
        arsort( $scores );
        return array_keys( array_slice( $scores, 0, 3, true ) );
    }

    public static function get_conversation_labels( int $conversation_id ): array {
        global $wpdb;
        return $wpdb->get_col(
            $wpdb->prepare(
                "SELECT label FROM {$wpdb->prefix}seedmore_conversation_labels WHERE conversation_id = %d ORDER BY id ASC",
                $conversation_id
            )
        ) ?: [];
    }

    public static function save_conversation_labels( int $conversation_id, array $labels ): void {
        global $wpdb;
        $table   = $wpdb->prefix . 'seedmore_conversation_labels';
        $allowed = array_keys( self::label_topic_map() );
        $wpdb->delete( $table, [ 'conversation_id' => $conversation_id ] );
        foreach ( $labels as $label ) {
            $label = sanitize_text_field( $label );
            if ( $label === '' || ! in_array( $label, $allowed, true ) ) continue;
            $wpdb->insert( $table, [ 'conversation_id' => $conversation_id, 'label' => $label ] );
        }
    }

    public static function get_labels_for_conversations( array $ids ): array {
        global $wpdb;
        if ( empty( $ids ) ) return [];
        $ids    = array_map( 'intval', $ids );
        $ids_in = implode( ',', $ids );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            "SELECT conversation_id, label FROM {$wpdb->prefix}seedmore_conversation_labels WHERE conversation_id IN ($ids_in) ORDER BY id ASC",
            ARRAY_A
        ) ?: [];
        $map = [];
        foreach ( $rows as $row ) {
            $map[ (int) $row['conversation_id'] ][] = $row['label'];
        }
        return $map;
    }

    public static function insert_conversation_note( int $conversation_id, string $note, string $author ): array {
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'seedmore_conversation_notes',
            [
                'conversation_id' => $conversation_id,
                'note'            => sanitize_textarea_field( $note ),
                'author'          => sanitize_text_field( $author ),
                'created_at'      => current_time( 'mysql' ),
            ]
        );
        return [
            'id'              => (int) $wpdb->insert_id,
            'note'            => sanitize_textarea_field( $note ),
            'author'          => sanitize_text_field( $author ),
            'created_at'      => current_time( 'mysql' ),
        ];
    }

    public static function get_conversation_notes( int $conversation_id ): array {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}seedmore_conversation_notes WHERE conversation_id = %d ORDER BY created_at ASC",
                $conversation_id
            ),
            ARRAY_A
        ) ?: [];
    }

    public static function insert_referral_note( int $referral_id, string $note, string $author ): array {
        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'seedmore_referral_notes',
            [
                'referral_id' => $referral_id,
                'note'        => sanitize_textarea_field( $note ),
                'author'      => sanitize_text_field( $author ),
                'created_at'  => current_time( 'mysql' ),
            ]
        );
        return [
            'id'         => (int) $wpdb->insert_id,
            'note'       => sanitize_textarea_field( $note ),
            'author'     => sanitize_text_field( $author ),
            'created_at' => current_time( 'mysql' ),
        ];
    }

    public static function get_notes_for_referrals( array $ids ): array {
        global $wpdb;
        if ( empty( $ids ) ) return [];
        $ids        = array_map( 'intval', $ids );
        $ids_in     = implode( ',', $ids );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}seedmore_referral_notes WHERE referral_id IN ($ids_in) ORDER BY created_at ASC",
            ARRAY_A
        ) ?: [];
        $map = [];
        foreach ( $rows as $row ) {
            $map[ (int) $row['referral_id'] ][] = $row;
        }
        return $map;
    }

    public static function get_messages_by_session( string $session_id ): array {
        global $wpdb;
        $conv = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}seedmore_conversations WHERE session_id = %s LIMIT 1",
                $session_id
            ),
            ARRAY_A
        );
        if ( ! $conv ) return [];
        return self::get_messages( (int) $conv['id'] );
    }

    // ── Privacy ────────────────────────────────────────────────

    private static function redact_names( string $content ): string {
        $content = preg_replace(
            '/\b(my (?:son|daughter|child|kid|student)|name is)\s+[A-Z][a-z]{1,20}\b/',
            '$1 ****',
            $content
        );
        $content = preg_replace(
            '/\b(?:named?|called)\s+[A-Z][a-z]{1,20}\b/',
            'named ****',
            $content
        );
        return $content;
    }
}
