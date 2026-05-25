<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class Seedmore_Admin {

    private static $instance = null;
    private $settings;

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->settings = Seedmore_Settings::instance();
        add_action( 'admin_menu',                [ $this, 'add_menu' ] );
        add_action( 'admin_init',                [ $this, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts',     [ $this, 'enqueue_assets' ] );
        add_action( 'admin_post_seedmore_delete_conversation',  [ $this, 'handle_delete_conversation' ] );
        add_action( 'admin_post_seedmore_export_csv',           [ $this, 'handle_export_csv' ] );
        add_action( 'admin_post_seedmore_upload_knowledge',     [ $this, 'handle_upload_knowledge' ] );
        add_action( 'admin_post_seedmore_delete_knowledge',     [ $this, 'handle_delete_knowledge' ] );
        add_action( 'admin_post_seedmore_import_json',          [ $this, 'handle_import_json' ] );
        add_action( 'admin_post_seedmore_download_archive',      [ $this, 'handle_download_archive' ] );
        add_action( 'admin_post_seedmore_download_archive_xlsx', [ $this, 'handle_download_archive_xlsx' ] );
        add_action( 'wp_ajax_seedmore_get_conversation',        [ $this, 'ajax_get_conversation' ] );
        add_action( 'wp_ajax_seedmore_delete_conversations',    [ $this, 'ajax_delete_conversations' ] );
        add_action( 'wp_ajax_seedmore_archive_conversations',   [ $this, 'ajax_archive_conversations' ] );
        add_action( 'wp_ajax_seedmore_update_referral',         [ $this, 'ajax_update_referral' ] );
        add_action( 'wp_ajax_seedmore_delete_referral',         [ $this, 'ajax_delete_referral' ] );
        add_action( 'wp_ajax_seedmore_add_referral_note',        [ $this, 'ajax_add_referral_note' ] );
        add_action( 'wp_ajax_seedmore_add_conversation_note',      [ $this, 'ajax_add_conversation_note' ] );
        add_action( 'wp_ajax_seedmore_update_conversation_labels', [ $this, 'ajax_update_conversation_labels' ] );
        add_action( 'wp_ajax_seedmore_search_conversations',       [ $this, 'ajax_search_conversations' ] );
    }

    public function add_menu() {
        add_menu_page(
            'Seedmore',
            'Seedmore',
            'manage_options',
            'seedmore',
            [ $this, 'render_page' ],
            'dashicons-format-chat',
            58
        );
    }

    public function enqueue_assets( $hook ) {
        if ( 'toplevel_page_seedmore' !== $hook ) return;
        wp_enqueue_style( 'seedmore-admin', SEEDMORE_URL . 'assets/css/admin.css', [], SEEDMORE_VERSION );
        wp_add_inline_script( 'jquery', 'var seedmoreAdminNonce=' . wp_json_encode( wp_create_nonce( 'seedmore_admin_nonce' ) ) . ';var seedmoreAjaxUrl=' . wp_json_encode( admin_url( 'admin-ajax.php' ) ) . ';' );
    }

    public function register_settings() {
        register_setting( 'seedmore_settings_group', 'seedmore_settings', [
            'sanitize_callback' => [ $this, 'sanitize_settings' ],
        ] );
    }

    public function sanitize_settings( $input ): array {
        $current  = get_option( 'seedmore_settings', Seedmore_Settings::defaults() );
        $defaults = Seedmore_Settings::defaults();
        $clean    = [];

        foreach ( $defaults as $key => $default ) {
            // Always fall back to the current saved value, not the hardcoded default,
            // so uploading a new version never silently resets user-configured fields.
            $saved = $current[ $key ] ?? $default;

            if ( 'api_key' === $key ) {
                $clean['api_key'] = ( isset( $input['api_key'] ) && strpos( $input['api_key'], '••' ) === false )
                    ? sanitize_text_field( $input['api_key'] )
                    : ( $current['api_key'] ?? '' );
                continue;
            }
            if ( 'referral_notify_email' === $key ) {
                $raw = $input['referral_notify_email'] ?? null;
                $clean['referral_notify_email'] = ( $raw !== null )
                    ? sanitize_email( $raw )
                    : (string) $saved;
                continue;
            }
            if ( is_bool( $default ) ) {
                $clean[ $key ] = isset( $input[ $key ] ) ? ! empty( $input[ $key ] ) : (bool) $saved;
            } elseif ( is_int( $default ) ) {
                $clean[ $key ] = isset( $input[ $key ] ) ? (int) $input[ $key ] : (int) $saved;
            } elseif ( is_float( $default ) ) {
                $clean[ $key ] = isset( $input[ $key ] ) ? (float) $input[ $key ] : (float) $saved;
            } elseif ( is_array( $default ) ) {
                $clean[ $key ] = isset( $input[ $key ] ) ? (array) $input[ $key ] : (array) $saved;
            } else {
                $clean[ $key ] = sanitize_textarea_field( $input[ $key ] ?? (string) $saved );
            }
        }
        return $clean;
    }

    // ── Handlers ───────────────────────────────────────────────

    public function handle_upload_knowledge() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'seedmore_upload_knowledge' );

        $redirect = admin_url( 'admin.php?page=seedmore&tab=knowledge' );

        if ( empty( $_FILES['knowledge_file']['name'] ) ) {
            wp_safe_redirect( $redirect . '&error=no_file' );
            exit;
        }

        $file      = $_FILES['knowledge_file'];
        $ext       = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        $allowed   = [ 'txt', 'md', 'pdf' ];

        if ( ! in_array( $ext, $allowed, true ) ) {
            wp_safe_redirect( $redirect . '&error=invalid_type' );
            exit;
        }

        $upload_dir = wp_upload_dir();
        $target_dir = trailingslashit( $upload_dir['basedir'] ) . 'seedmore/';
        wp_mkdir_p( $target_dir );

        $safe_name = sanitize_file_name( $file['name'] );
        $target    = $target_dir . wp_unique_filename( $target_dir, $safe_name );

        if ( ! move_uploaded_file( $file['tmp_name'], $target ) ) {
            wp_safe_redirect( $redirect . '&error=upload_failed' );
            exit;
        }

        $content = '';
        if ( in_array( $ext, [ 'txt', 'md' ], true ) ) {
            $raw     = file_get_contents( $target );
            $content = $raw ? wp_check_invalid_utf8( $raw, true ) : '';
        } elseif ( 'pdf' === $ext ) {
            $content = self::extract_pdf_text( $target );
        }

        $title = sanitize_text_field( $_POST['knowledge_title'] ?? '' );
        if ( empty( $title ) ) {
            $title = pathinfo( $file['name'], PATHINFO_FILENAME );
        }

        Seedmore_DB::save_knowledge(
            $title,
            basename( $target ),
            $file['type'] ?? 'application/octet-stream',
            (int) $file['size'],
            $content
        );

        wp_safe_redirect( $redirect . '&uploaded=1' );
        exit;
    }

    public function handle_import_json() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'seedmore_import_json' );

        $redirect = admin_url( 'admin.php?page=seedmore&tab=conversations' );

        if ( empty( $_FILES['import_file']['name'] ) ) {
            wp_safe_redirect( $redirect . '&import_error=no_file' );
            exit;
        }

        $ext = strtolower( pathinfo( $_FILES['import_file']['name'], PATHINFO_EXTENSION ) );
        if ( 'json' !== $ext ) {
            wp_safe_redirect( $redirect . '&import_error=invalid_type' );
            exit;
        }

        $raw = file_get_contents( $_FILES['import_file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        if ( false === $raw ) {
            wp_safe_redirect( $redirect . '&import_error=read_failed' );
            exit;
        }

        $data = json_decode( $raw, true );
        if ( ! is_array( $data ) ) {
            wp_safe_redirect( $redirect . '&import_error=invalid_json' );
            exit;
        }

        // Accept either a flat array of conversations OR a wrapped archive
        // ({ "conversations": [...] }) — the format this plugin's own monthly
        // archive export produces, so archive files round-trip cleanly.
        if ( isset( $data['conversations'] ) && is_array( $data['conversations'] ) ) {
            $data = $data['conversations'];
        }

        $imported = 0;
        $skipped  = 0;

        foreach ( $data as $item ) {
            if ( ! is_array( $item ) || empty( $item['messages'] ) || ! is_array( $item['messages'] ) ) {
                $skipped++;
                continue;
            }
            $valid_msgs = array_filter( $item['messages'], function( $m ) {
                return ! empty( $m['content'] ) && in_array( $m['role'] ?? '', [ 'user', 'assistant' ], true );
            } );
            if ( empty( $valid_msgs ) ) {
                $skipped++;
                continue;
            }
            $item['messages'] = array_values( $valid_msgs );

            // Normalize external format: map created/updated → started_at/updated_at
            if ( empty( $item['started_at'] ) && ! empty( $item['created'] ) ) {
                $item['started_at'] = $item['created'];
            }
            if ( empty( $item['updated_at'] ) && ! empty( $item['updated'] ) ) {
                $item['updated_at'] = $item['updated'];
            }

            Seedmore_DB::import_conversation( $item );
            $imported++;
        }

        $redirect .= '&imported=' . $imported;
        if ( $skipped > 0 ) {
            $redirect .= '&skipped=' . $skipped;
        }
        wp_safe_redirect( $redirect );
        exit;
    }

    public function handle_delete_knowledge() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'seedmore_delete_knowledge' );

        $id = (int) ( $_POST['knowledge_id'] ?? 0 );
        if ( $id > 0 ) {
            Seedmore_DB::delete_knowledge( $id );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=seedmore&tab=knowledge&deleted=1' ) );
        exit;
    }

    private static function extract_pdf_text( string $path ): string {
        $raw = @file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        if ( ! $raw ) return '';

        $text = '';
        if ( preg_match_all( '/\(([^)\\\\]*(?:\\\\.[^)\\\\]*)*)\)\s*T[jJ]/s', $raw, $m ) ) {
            foreach ( $m[1] as $chunk ) {
                $text .= stripcslashes( $chunk ) . ' ';
            }
        }
        $text = preg_replace( '/\s+/', ' ', $text );
        return sanitize_textarea_field( trim( $text ) );
    }

    public function handle_delete_conversation() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'seedmore_delete_conversation' );

        $id = (int) ( $_POST['conversation_id'] ?? 0 );
        if ( $id > 0 ) {
            Seedmore_DB::delete_conversation( $id );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=seedmore&tab=dashboard&deleted=1' ) );
        exit;
    }

    public function handle_export_csv() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'seedmore_export_csv' );

        $start = sanitize_text_field( $_POST['export_start'] ?? '2000-01-01' );
        $end   = sanitize_text_field( $_POST['export_end']   ?? gmdate( 'Y-m-d' ) );

        $rows = Seedmore_DB::get_export_data( $start . ' 00:00:00', $end . ' 23:59:59' );

        $filename = 'seedmore-conversations-' . gmdate( 'Y-m-d' ) . '.csv';
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

        $out = fopen( 'php://output', 'w' );
        fputcsv( $out, [ 'conversation_id', 'started_at', 'status', 'language', 'role', 'content', 'message_at' ] );
        foreach ( $rows as $row ) {
            fputcsv( $out, [
                $row['conversation_id'],
                $row['started_at'],
                $row['status'],
                $row['language'] ?? '',
                $row['role'],
                $row['content'],
                $row['message_at'],
            ] );
        }
        fclose( $out );
        exit;
    }

    public function handle_download_archive() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'seedmore_download_archive' );

        $file = sanitize_file_name( $_GET['file'] ?? '' );
        if ( empty( $file ) || ! preg_match( '/^archive-[\d\-]+\.json$/', $file ) ) {
            wp_die( 'Invalid archive file.' );
        }

        $upload_dir = wp_upload_dir();
        $filepath   = $upload_dir['basedir'] . '/seedmore/archives/' . $file;

        if ( ! file_exists( $filepath ) ) {
            wp_die( 'Archive file not found.' );
        }

        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . $file . '"' );
        header( 'Content-Length: ' . filesize( $filepath ) );
        readfile( $filepath ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        exit;
    }

    public function handle_download_archive_xlsx() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'seedmore_download_archive' );

        $file = sanitize_file_name( $_GET['file'] ?? '' );
        if ( empty( $file ) || ! preg_match( '/^archive-[\d\-]+\.json$/', $file ) ) {
            wp_die( 'Invalid archive file.' );
        }

        $upload_dir = wp_upload_dir();
        $filepath   = $upload_dir['basedir'] . '/seedmore/archives/' . $file;
        if ( ! file_exists( $filepath ) ) wp_die( 'Archive file not found.' );

        $data = json_decode( file_get_contents( $filepath ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        if ( ! is_array( $data ) ) wp_die( 'Invalid archive.' );

        $headers = [ 'conversation_id', 'started_at', 'status', 'language', 'role', 'content', 'message_at' ];
        $rows    = [];
        foreach ( $data['conversations'] ?? [] as $conv ) {
            foreach ( $conv['messages'] ?? [] as $msg ) {
                $rows[] = [
                    $conv['id']       ?? '',
                    $conv['started_at'] ?? '',
                    $conv['status']   ?? '',
                    $conv['language'] ?? '',
                    $msg['role']      ?? '',
                    $msg['content']   ?? '',
                    $msg['created_at'] ?? '',
                ];
            }
        }

        $tmp = $this->build_xlsx( $headers, $rows );
        if ( ! $tmp ) wp_die( 'Could not generate Excel file. ZipArchive extension may be missing.' );

        $out_name = preg_replace( '/\.json$/', '.xlsx', $file );
        header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
        header( 'Content-Disposition: attachment; filename="' . $out_name . '"' );
        header( 'Content-Length: ' . filesize( $tmp ) );
        readfile( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        unlink( $tmp );   // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
        exit;
    }

    private function build_xlsx( array $headers, array $rows ): string|false {
        if ( ! class_exists( 'ZipArchive' ) ) return false;

        $tmp = wp_tempnam( 'seedmore' ) . '.xlsx';
        $zip = new ZipArchive();
        if ( true !== $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) return false;

        $zip->addFromString( '[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>' );

        $zip->addFromString( '_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>' );

        $zip->addFromString( 'xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets><sheet name="Conversations" sheetId="1" r:id="rId1"/></sheets>
</workbook>' );

        $zip->addFromString( 'xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>' );

        // Style 0 = normal, style 1 = bold header
        $zip->addFromString( 'xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="2">
    <font><sz val="11"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><name val="Calibri"/></font>
  </fonts>
  <fills count="2">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
  </fills>
  <borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="2">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>
  </cellXfs>
</styleSheet>' );

        $zip->addFromString( 'xl/worksheets/sheet1.xml', $this->xlsx_sheet_xml( $headers, $rows ) );
        $zip->close();
        return $tmp;
    }

    private function xlsx_sheet_xml( array $headers, array $rows ): string {
        $alpha = range( 'A', 'Z' );
        $xml   = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
               . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        // Header row (bold, style index 1)
        $xml .= '<row r="1">';
        foreach ( $headers as $ci => $h ) {
            $ref  = $alpha[ $ci ] . '1';
            $val  = htmlspecialchars( (string) $h, ENT_XML1, 'UTF-8' );
            $xml .= '<c r="' . $ref . '" t="inlineStr" s="1"><is><t>' . $val . '</t></is></c>';
        }
        $xml .= '</row>';

        foreach ( $rows as $ri => $row ) {
            $rn   = $ri + 2;
            $xml .= '<row r="' . $rn . '">';
            foreach ( $row as $ci => $val ) {
                $ref = $alpha[ $ci ] . $rn;
                $v   = htmlspecialchars( (string) $val, ENT_XML1, 'UTF-8' );
                $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . $v . '</t></is></c>';
            }
            $xml .= '</row>';
        }

        $xml .= '</sheetData></worksheet>';
        return $xml;
    }

    // ── Page Render ────────────────────────────────────────────

    public function render_page() {
        $tab = sanitize_key( $_GET['tab'] ?? 'dashboard' );
        ?>
        <div class="wrap seedmore-admin-wrap<?php echo 'conversations' === $tab ? ' seedmore-admin-wrap--wide' : ''; ?>">
            <h1>
                <span class="seedmore-logo"><?php esc_html_e( 'Seedmore', 'seedmore' ); ?></span>
                <small>by Georgia Appleseed</small>
            </h1>

            <nav class="nav-tab-wrapper">
                <?php foreach ( [ 'dashboard' => 'Dashboard', 'chatbot' => 'Chatbot', 'knowledge' => 'Knowledge', 'conversations' => 'Conversations', 'referrals' => 'Referrals', 'settings' => 'Settings' ] as $slug => $label ) : ?>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=seedmore&tab=' . $slug ) ); ?>"
                       class="nav-tab <?php echo $tab === $slug ? 'nav-tab-active' : ''; ?>">
                        <?php echo esc_html( $label ); ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="seedmore-tab-content">
                <?php
                if ( 'conversations' === $tab )   $this->render_tab_conversations();
                elseif ( 'export' === $tab )       $this->render_tab_conversations(); // legacy redirect
                elseif ( 'settings' === $tab )    $this->render_tab_settings();
                elseif ( 'chatbot' === $tab )     $this->render_tab_chatbot();
                elseif ( 'knowledge' === $tab )   $this->render_tab_knowledge();
                elseif ( 'referrals' === $tab )   $this->render_tab_referrals();
                else                               $this->render_tab_dashboard();
                ?>
            </div>
        </div>
        <?php
    }

    // ── Tab: Dashboard ─────────────────────────────────────────

    private function render_usage_widget() {
        $daily_rows   = Seedmore_DB::get_usage_by_day( 7 );
        $monthly_rows = Seedmore_DB::get_usage_by_month( 6 );

        // Build a full 7-day map (fill zeroes for days with no data)
        $daily_map = [];
        for ( $i = 6; $i >= 0; $i-- ) {
            $d = gmdate( 'Y-m-d', strtotime( "-{$i} days" ) );
            $daily_map[ $d ] = [ 'date' => $d, 'total_tokens' => 0, 'cost_usd' => 0, 'queries' => 0 ];
        }
        foreach ( $daily_rows as $row ) {
            if ( isset( $daily_map[ $row['date'] ] ) ) {
                $daily_map[ $row['date'] ] = $row;
            }
        }

        $daily_js = [];
        foreach ( array_values( $daily_map ) as $row ) {
            $daily_js[] = [
                'label'   => gmdate( 'D, M j', strtotime( $row['date'] ) ),
                'cost'    => round( (float) $row['cost_usd'], 6 ),
                'tokens'  => (int) $row['total_tokens'],
                'queries' => (int) $row['queries'],
            ];
        }

        // Build a full 6-month map
        $monthly_map = [];
        for ( $i = 5; $i >= 0; $i-- ) {
            $m = gmdate( 'Y-m', strtotime( "-{$i} months" ) );
            $monthly_map[ $m ] = [ 'label' => gmdate( 'M Y', strtotime( $m . '-01' ) ), 'cost' => 0, 'tokens' => 0, 'queries' => 0 ];
        }
        foreach ( $monthly_rows as $row ) {
            if ( isset( $monthly_map[ $row['month'] ] ) ) {
                $monthly_map[ $row['month'] ]['cost']    = round( (float) $row['cost_usd'], 6 );
                $monthly_map[ $row['month'] ]['tokens']  = (int) $row['total_tokens'];
                $monthly_map[ $row['month'] ]['queries'] = (int) $row['queries'];
            }
        }
        ?>
        <div class="seedmore-usage-card">
            <div class="seedmore-usage-header">
                <span class="seedmore-usage-title">Usage</span>
                <div class="seedmore-usage-period-toggle">
                    <button class="seedmore-period-btn seedmore-period-btn--active" data-period="daily">Daily</button>
                    <button class="seedmore-period-btn" data-period="monthly">Monthly</button>
                </div>
            </div>
            <div class="seedmore-usage-body">
                <div class="seedmore-metric-tabs">
                    <button class="seedmore-metric-tab seedmore-metric-tab--active" data-metric="cost">Price</button>
                    <button class="seedmore-metric-tab" data-metric="tokens">Units</button>
                    <button class="seedmore-metric-tab" data-metric="queries">Queries</button>
                </div>
                <div class="seedmore-usage-summary">
                    <span class="seedmore-usage-big-number"></span>
                    <span class="seedmore-usage-summary-label"></span>
                </div>
                <div class="seedmore-usage-bars" id="seedmore-usage-bars"></div>
            </div>
        </div>

        <script>
        (function() {
            var daily   = <?php echo wp_json_encode( array_values( $daily_js ) ); ?>;
            var monthly = <?php echo wp_json_encode( array_values( $monthly_map ) ); ?>;
            var metric  = 'cost';
            var period  = 'daily';

            function data()  { return period === 'daily' ? daily : monthly; }
            function count() { return data().length; }

            function val( item ) {
                return metric === 'cost' ? item.cost : metric === 'tokens' ? item.tokens : item.queries;
            }

            function fmt( v ) {
                if ( metric === 'cost' )    return v === 0 ? '0' : '$' + v.toFixed( 4 );
                if ( metric === 'tokens' )  return v.toLocaleString();
                return v.toLocaleString();
            }

            function fmtBig( total ) {
                if ( metric === 'cost' )   return '$' + total.toFixed( 3 );
                return total.toLocaleString();
            }

            function summaryLabel() {
                var unit   = metric === 'cost' ? 'price' : metric === 'tokens' ? 'tokens' : 'queries';
                var period_label = period === 'daily' ? count() + ' days' : count() + ' months';
                return unit + ' over the last ' + period_label;
            }

            function render() {
                var d    = data();
                var max  = Math.max.apply( null, d.map( val ) ) || 1;
                var tot  = d.reduce( function( s, item ) { return s + val( item ); }, 0 );

                document.querySelector( '.seedmore-usage-big-number' ).textContent = fmtBig( tot );
                document.querySelector( '.seedmore-usage-summary-label' ).textContent = summaryLabel();

                var container = document.getElementById( 'seedmore-usage-bars' );
                container.innerHTML = '';

                d.slice().reverse().forEach( function( item ) {
                    var v   = val( item );
                    var pct = max > 0 ? ( v / max * 100 ) : 0;

                    var row = document.createElement( 'div' );
                    row.className = 'seedmore-bar-row';

                    var lbl = document.createElement( 'span' );
                    lbl.className = 'seedmore-bar-label';
                    lbl.textContent = item.label;

                    var track = document.createElement( 'div' );
                    track.className = 'seedmore-bar-track';

                    var fill = document.createElement( 'div' );
                    fill.className = 'seedmore-bar-fill' + ( v > 0 ? ' seedmore-bar-fill--active' : '' );
                    fill.style.width = pct.toFixed( 1 ) + '%';

                    var valEl = document.createElement( 'span' );
                    valEl.className = 'seedmore-bar-value' + ( v === 0 ? ' seedmore-bar-value--zero' : '' );
                    valEl.textContent = v === 0 ? '0' : fmt( v );

                    track.appendChild( fill );
                    row.appendChild( lbl );
                    row.appendChild( track );
                    row.appendChild( valEl );
                    container.appendChild( row );
                } );
            }

            document.querySelectorAll( '.seedmore-metric-tab' ).forEach( function( btn ) {
                btn.addEventListener( 'click', function() {
                    document.querySelectorAll( '.seedmore-metric-tab' ).forEach( function( b ) {
                        b.classList.remove( 'seedmore-metric-tab--active' );
                    } );
                    btn.classList.add( 'seedmore-metric-tab--active' );
                    metric = btn.dataset.metric;
                    render();
                } );
            } );

            document.querySelectorAll( '.seedmore-period-btn' ).forEach( function( btn ) {
                btn.addEventListener( 'click', function() {
                    document.querySelectorAll( '.seedmore-period-btn' ).forEach( function( b ) {
                        b.classList.remove( 'seedmore-period-btn--active' );
                    } );
                    btn.classList.add( 'seedmore-period-btn--active' );
                    period = btn.dataset.period;
                    render();
                } );
            } );

            render();
        })();
        </script>
        <?php
    }

    private function render_tab_dashboard() {
        $this->render_yearly_summary();
        $this->render_monthly_summary();
        $this->render_peak_hours();
        $this->render_usage_widget();
    }

    private function render_yearly_summary() {
        $all_years  = Seedmore_DB::get_available_years();
        $current_yr = gmdate( 'Y' );

        // Always offer current year and previous year in the picker, even with no data.
        foreach ( [ $current_yr, (string) ( (int) $current_yr - 1 ) ] as $y ) {
            if ( ! in_array( $y, $all_years, true ) ) {
                $all_years[] = $y;
            }
        }
        rsort( $all_years );

        $selected = sanitize_text_field( wp_unslash( $_GET['summary_year'] ?? $current_yr ) );
        if ( ! preg_match( '/^\d{4}$/', $selected ) ) {
            $selected = $current_yr;
        }

        $year     = $selected;
        $base_url = admin_url( 'admin.php?page=seedmore' );

        $stats     = Seedmore_DB::get_yearly_conversation_stats( $year );
        $breakdown = Seedmore_DB::get_yearly_monthly_breakdown( $year );
        $topics    = Seedmore_DB::get_yearly_top_keywords( $year );
        $cost      = Seedmore_DB::get_yearly_cost( $year );
        $referrals = Seedmore_DB::get_yearly_referral_count( $year );

        $total_conv = (int) $stats['total_conversations'];
        $avg_msgs   = (float) $stats['avg_messages'];
        $median_sec = (int) $stats['median_duration_seconds'];
        $urgent_cnt = (int) $stats['urgent_count'];
        $peak_month = $stats['peak_month'];
        $median_min = $median_sec > 0 ? round( $median_sec / 60, 1 ) : 0;

        $month_names = [
            '01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr',
            '05' => 'May', '06' => 'Jun', '07' => 'Jul', '08' => 'Aug',
            '09' => 'Sep', '10' => 'Oct', '11' => 'Nov', '12' => 'Dec',
        ];
        ?>
        <div class="seedmore-yearly-summary">
            <div class="seedmore-monthly-header">
                <h2 class="seedmore-monthly-title">Yearly Summary</h2>
                <form method="get" action="<?php echo esc_url( $base_url ); ?>" class="seedmore-monthly-month-form">
                    <input type="hidden" name="page" value="seedmore">
                    <select name="summary_year" onchange="this.form.submit()" class="seedmore-month-picker-select" aria-label="Select year">
                        <?php foreach ( $all_years as $yr ) : ?>
                            <option value="<?php echo esc_attr( $yr ); ?>"
                                <?php selected( $yr, $selected ); ?>>
                                <?php echo esc_html( $yr ); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <?php if ( $total_conv === 0 ) : ?>
                <p class="seedmore-monthly-empty">No conversations recorded for <?php echo esc_html( $year ); ?> yet.</p>
            <?php else : ?>

            <!-- Key Metrics -->
            <div class="seedmore-metrics-grid seedmore-metrics-grid--5">
                <div class="seedmore-metric-card">
                    <div class="seedmore-metric-value"><?php echo esc_html( number_format( $total_conv ) ); ?></div>
                    <div class="seedmore-metric-label">Total Conversations</div>
                </div>

                <div class="seedmore-metric-card <?php echo $urgent_cnt > 0 ? 'seedmore-metric-urgent' : ''; ?>">
                    <div class="seedmore-metric-value"><?php echo esc_html( $urgent_cnt ); ?></div>
                    <div class="seedmore-metric-label">Urgent Cases</div>
                    <?php if ( $urgent_cnt > 0 && $total_conv > 0 ) :
                        $u_pct = round( $urgent_cnt / $total_conv * 100 );
                        ?>
                        <div class="seedmore-metric-trend"><?php echo esc_html( $u_pct . '% of conversations' ); ?></div>
                    <?php endif; ?>
                </div>

                <div class="seedmore-metric-card">
                    <div class="seedmore-metric-value"><?php echo $avg_msgs > 0 ? esc_html( $avg_msgs ) : '—'; ?></div>
                    <div class="seedmore-metric-label">Avg Messages / Convo</div>
                </div>

                <div class="seedmore-metric-card">
                    <div class="seedmore-metric-value"><?php echo $median_min > 0 ? esc_html( $median_min . ' min' ) : '—'; ?></div>
                    <div class="seedmore-metric-label">Median Session Duration</div>
                </div>

                <div class="seedmore-metric-card">
                    <div class="seedmore-metric-value"><?php echo esc_html( number_format( $referrals ) ); ?></div>
                    <div class="seedmore-metric-label">Referrals Submitted</div>
                </div>
            </div>

            <!-- Month-by-month bar chart -->
            <div class="seedmore-yearly-chart-wrap">
                <div class="seedmore-yearly-chart-header">
                    <h3 class="seedmore-monthly-subtitle">Conversations by Month</h3>
                    <?php if ( $cost > 0 ) : ?>
                        <span class="seedmore-yearly-cost-badge">$<?php echo esc_html( number_format( $cost, 2 ) ); ?> total API cost</span>
                    <?php endif; ?>
                </div>
                <?php $max_month = max( $breakdown ) ?: 1; ?>
                <div class="seedmore-bar-chart">
                    <?php foreach ( $breakdown as $mon => $cnt ) :
                        $bar_h   = $max_month > 0 ? round( $cnt / $max_month * 100 ) : 0;
                        $is_peak = ( $peak_month === $year . '-' . $mon );
                        ?>
                        <div class="seedmore-bar-chart-col<?php echo $is_peak ? ' seedmore-bar-peak' : ''; ?>">
                            <div class="seedmore-bar-chart-bar-wrap">
                                <div class="seedmore-bar-chart-bar" style="height:<?php echo esc_attr( $bar_h ); ?>%" title="<?php echo esc_attr( $month_names[ $mon ] . ': ' . $cnt ); ?>"></div>
                            </div>
                            <div class="seedmore-bar-chart-count"><?php echo $cnt > 0 ? esc_html( number_format( $cnt ) ) : ''; ?></div>
                            <div class="seedmore-bar-chart-label"><?php echo esc_html( $month_names[ $mon ] ); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ( $peak_month ) :
                    $peak_label = gmdate( 'F', strtotime( $peak_month . '-01' ) );
                    $peak_count = $breakdown[ substr( $peak_month, 5 ) ] ?? 0;
                    ?>
                    <p class="seedmore-yearly-peak-note">
                        <span class="seedmore-bar-peak-dot"></span>
                        Peak month: <strong><?php echo esc_html( $peak_label ); ?></strong>
                        with <?php echo esc_html( number_format( $peak_count ) ); ?> conversations
                    </p>
                <?php endif; ?>
            </div>

            <!-- Top topics for the year -->
            <?php if ( ! empty( $topics ) ) :
                $max_t = max( $topics );
                ?>
            <div class="seedmore-yearly-topics">
                <h3 class="seedmore-monthly-subtitle">Top Topics &amp; Concerns — <?php echo esc_html( $year ); ?></h3>
                <ul class="seedmore-kw-list">
                    <?php foreach ( $topics as $topic => $count ) :
                        $bar_pct = $max_t > 0 ? round( $count / $max_t * 100 ) : 0;
                        ?>
                        <li class="seedmore-kw-item">
                            <span class="seedmore-kw-name"><?php echo esc_html( $topic ); ?></span>
                            <span class="seedmore-kw-bar-wrap">
                                <span class="seedmore-kw-bar" style="width:<?php echo esc_attr( $bar_pct ); ?>%"></span>
                            </span>
                            <span class="seedmore-kw-count"><?php echo esc_html( $count ); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <?php endif; // end if $total_conv === 0 ?>
        </div><!-- .seedmore-yearly-summary -->
        <?php
    }

    private function render_peak_hours() {
        // Reuse the same selected month from render_monthly_summary
        $current_ym = gmdate( 'Y-m' );
        $selected   = sanitize_text_field( wp_unslash( $_GET['summary_month'] ?? $current_ym ) );
        if ( ! preg_match( '/^\d{4}-\d{2}$/', $selected ) ) {
            $selected = $current_ym;
        }

        $hourly     = Seedmore_DB::get_monthly_hourly_breakdown( $selected );
        $dow        = Seedmore_DB::get_monthly_dow_breakdown( $selected );
        $total      = array_sum( $hourly );

        if ( $total === 0 ) return;

        $max_hour = max( $hourly ) ?: 1;
        $max_dow  = max( $dow )   ?: 1;

        $peak_hour = (int) array_search( max( $hourly ), $hourly, true );
        $peak_dow  = array_search( max( $dow ), $dow, true );

        // Hour labels: show at 0,6,12,18 — others blank
        $hour_labels = [];
        for ( $h = 0; $h < 24; $h++ ) {
            if ( $h === 0 )  { $hour_labels[] = '12 AM'; }
            elseif ( $h === 6 )  { $hour_labels[] = '6 AM'; }
            elseif ( $h === 12 ) { $hour_labels[] = '12 PM'; }
            elseif ( $h === 18 ) { $hour_labels[] = '6 PM'; }
            else { $hour_labels[] = ''; }
        }

        $month_label = gmdate( 'F Y', strtotime( $selected . '-01' ) );
        ?>
        <div class="seedmore-peak-hours">
            <div class="seedmore-monthly-header">
                <h2 class="seedmore-monthly-title">Peak Hours — <?php echo esc_html( $month_label ); ?></h2>
            </div>

            <div class="seedmore-peak-cols">

                <!-- Hour of Day -->
                <div class="seedmore-peak-col">
                    <h3 class="seedmore-monthly-subtitle">By Hour of Day</h3>
                    <div class="seedmore-bar-chart seedmore-bar-chart--hourly">
                        <?php foreach ( $hourly as $h => $cnt ) :
                            $bar_h    = round( $cnt / $max_hour * 100 );
                            $is_peak  = ( $h === $peak_hour && $cnt > 0 );
                            $label    = $hour_labels[ $h ];
                            $hour_ampm = $h === 0 ? '12 AM'
                                : ( $h < 12 ? $h . ' AM'
                                : ( $h === 12 ? '12 PM' : ( $h - 12 ) . ' PM' ) );
                            ?>
                            <div class="seedmore-bar-chart-col<?php echo $is_peak ? ' seedmore-bar-peak' : ''; ?>"
                                 title="<?php echo esc_attr( $hour_ampm . ' — ' . $cnt . ' conversation' . ( $cnt !== 1 ? 's' : '' ) ); ?>">
                                <div class="seedmore-bar-chart-bar-wrap">
                                    <div class="seedmore-bar-chart-bar" style="height:<?php echo esc_attr( $bar_h ); ?>%"></div>
                                </div>
                                <div class="seedmore-bar-chart-label"><?php echo esc_html( $label ); ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ( $cnt = $hourly[ $peak_hour ] ) :
                        $peak_ampm = $peak_hour === 0 ? '12 AM'
                            : ( $peak_hour < 12 ? $peak_hour . ' AM'
                            : ( $peak_hour === 12 ? '12 PM' : ( $peak_hour - 12 ) . ' PM' ) );
                        ?>
                        <p class="seedmore-yearly-peak-note">
                            <span class="seedmore-bar-peak-dot"></span>
                            Busiest hour: <strong><?php echo esc_html( $peak_ampm ); ?></strong>
                            with <?php echo esc_html( number_format( $cnt ) ); ?> conversation<?php echo $cnt !== 1 ? 's' : ''; ?>
                        </p>
                    <?php endif; ?>
                </div>

                <!-- Day of Week -->
                <div class="seedmore-peak-col">
                    <h3 class="seedmore-monthly-subtitle">By Day of Week</h3>
                    <div class="seedmore-bar-chart">
                        <?php foreach ( $dow as $day => $cnt ) :
                            $bar_h   = round( $cnt / $max_dow * 100 );
                            $is_peak = ( $day === $peak_dow && $cnt > 0 );
                            ?>
                            <div class="seedmore-bar-chart-col<?php echo $is_peak ? ' seedmore-bar-peak' : ''; ?>"
                                 title="<?php echo esc_attr( $day . ' — ' . $cnt . ' conversation' . ( $cnt !== 1 ? 's' : '' ) ); ?>">
                                <div class="seedmore-bar-chart-bar-wrap">
                                    <div class="seedmore-bar-chart-bar" style="height:<?php echo esc_attr( $bar_h ); ?>%"></div>
                                </div>
                                <div class="seedmore-bar-chart-count"><?php echo $cnt > 0 ? esc_html( $cnt ) : ''; ?></div>
                                <div class="seedmore-bar-chart-label"><?php echo esc_html( $day ); ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ( $peak_dow ) :
                        $peak_cnt = $dow[ $peak_dow ];
                        ?>
                        <p class="seedmore-yearly-peak-note">
                            <span class="seedmore-bar-peak-dot"></span>
                            Busiest day: <strong><?php echo esc_html( $peak_dow ); ?></strong>
                            with <?php echo esc_html( number_format( $peak_cnt ) ); ?> conversation<?php echo $peak_cnt !== 1 ? 's' : ''; ?>
                        </p>
                    <?php endif; ?>
                </div>

            </div><!-- .seedmore-peak-cols -->
        </div><!-- .seedmore-peak-hours -->
        <?php
    }

    private function render_monthly_summary() {
        // Determine selected month from GET param, falling back to current month
        $all_months  = Seedmore_DB::get_available_months();
        $current_ym  = gmdate( 'Y-m' );
        // Always ensure the current month appears in the list even with no data yet
        if ( ! in_array( $current_ym, $all_months, true ) ) {
            array_unshift( $all_months, $current_ym );
        }

        $selected = sanitize_text_field( wp_unslash( $_GET['summary_month'] ?? $current_ym ) );
        if ( ! preg_match( '/^\d{4}-\d{2}$/', $selected ) ) {
            $selected = $current_ym;
        }

        $year_month  = $selected;
        $month_label = gmdate( 'F Y', strtotime( $selected . '-01' ) );
        $last_month  = gmdate( 'Y-m', strtotime( $selected . '-01 -1 month' ) );

        $stats      = Seedmore_DB::get_monthly_conversation_stats( $year_month );
        $last_stats = Seedmore_DB::get_monthly_conversation_stats( $last_month );
        $topics     = Seedmore_DB::get_monthly_top_keywords( $year_month );
        $resp_types = Seedmore_DB::get_monthly_response_type_stats( $year_month );

        $total_conv = (int) $stats['total_conversations'];
        $avg_msgs   = (float) $stats['avg_messages'];
        $median_sec = (int) $stats['median_duration_seconds'];
        $urgent_cnt = (int) $stats['urgent_count'];
        $last_total = (int) $last_stats['total_conversations'];
        $median_min = $median_sec > 0 ? round( $median_sec / 60, 1 ) : 0;

        $base_url = admin_url( 'admin.php?page=seedmore' );
        ?>
        <div class="seedmore-monthly-summary">
            <div class="seedmore-monthly-header">
                <h2 class="seedmore-monthly-title">Monthly Summary</h2>
                <form method="get" action="<?php echo esc_url( $base_url ); ?>" class="seedmore-monthly-month-form">
                    <input type="hidden" name="page" value="seedmore">
                    <select name="summary_month" onchange="this.form.submit()" class="seedmore-month-picker-select" aria-label="Select month">
                        <?php foreach ( $all_months as $ym ) :
                            $lbl = gmdate( 'F Y', strtotime( $ym . '-01' ) );
                        ?>
                            <option value="<?php echo esc_attr( $ym ); ?>"
                                <?php selected( $ym, $selected ); ?>>
                                <?php echo esc_html( $lbl ); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <?php if ( $total_conv === 0 ) : ?>
                <p class="seedmore-monthly-empty">No conversations recorded for <?php echo esc_html( $month_label ); ?> yet.</p>
            <?php else : ?>

            <!-- Key Metrics -->
            <div class="seedmore-metrics-grid">
                <div class="seedmore-metric-card">
                    <div class="seedmore-metric-value"><?php echo esc_html( number_format( $total_conv ) ); ?></div>
                    <div class="seedmore-metric-label">Total Conversations</div>
                    <?php if ( $last_total > 0 ) :
                        $delta = $total_conv - $last_total;
                        $pct   = round( abs( $delta ) / $last_total * 100 );
                        $cls   = $delta >= 0 ? 'trend-up' : 'trend-down';
                        ?>
                        <div class="seedmore-metric-trend <?php echo esc_attr( $cls ); ?>">
                            <?php echo $delta >= 0 ? '▲' : '▼'; ?>
                            <?php echo esc_html( $pct . '% vs. last month' ); ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="seedmore-metric-card">
                    <div class="seedmore-metric-value"><?php echo $avg_msgs > 0 ? esc_html( $avg_msgs ) : '—'; ?></div>
                    <div class="seedmore-metric-label">Avg Messages / Conversation</div>
                </div>

                <div class="seedmore-metric-card">
                    <div class="seedmore-metric-value"><?php echo $median_min > 0 ? esc_html( $median_min . ' min' ) : '—'; ?></div>
                    <div class="seedmore-metric-label">Median Session Duration</div>
                </div>

                <div class="seedmore-metric-card <?php echo $urgent_cnt > 0 ? 'seedmore-metric-urgent' : ''; ?>">
                    <div class="seedmore-metric-value"><?php echo esc_html( $urgent_cnt ); ?></div>
                    <div class="seedmore-metric-label">Urgent Cases Flagged</div>
                </div>
            </div>

            <!-- Two-column: Topics + Trends -->
            <div class="seedmore-monthly-cols">

                <div class="seedmore-monthly-col">
                    <h3 class="seedmore-monthly-subtitle">Top Topics &amp; Concerns</h3>
                    <?php if ( empty( $topics ) ) : ?>
                        <p class="seedmore-monthly-empty-small">No keyword data found yet.</p>
                    <?php else :
                        $max_t = max( $topics );
                        ?>
                        <ul class="seedmore-kw-list">
                            <?php foreach ( $topics as $topic => $count ) :
                                $bar_pct = $max_t > 0 ? round( $count / $max_t * 100 ) : 0;
                                ?>
                                <li class="seedmore-kw-item">
                                    <span class="seedmore-kw-name"><?php echo esc_html( $topic ); ?></span>
                                    <span class="seedmore-kw-bar-wrap">
                                        <span class="seedmore-kw-bar" style="width:<?php echo esc_attr( $bar_pct ); ?>%"></span>
                                    </span>
                                    <span class="seedmore-kw-count"><?php echo esc_html( $count ); ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>

                <div class="seedmore-monthly-col">
                    <h3 class="seedmore-monthly-subtitle">Notable Trends</h3>
                    <ul class="seedmore-trends-list">
                        <?php
                        $has_trends = false;

                        if ( $last_total > 0 ) {
                            $has_trends = true;
                            $delta      = $total_conv - $last_total;
                            if ( $delta > 0 ) {
                                echo '<li class="trend-up"><span class="trend-arrow">▲</span> Conversations up by <strong>' . esc_html( $delta ) . '</strong> vs. last month</li>';
                            } elseif ( $delta < 0 ) {
                                echo '<li class="trend-down"><span class="trend-arrow">▼</span> Conversations down by <strong>' . esc_html( abs( $delta ) ) . '</strong> vs. last month</li>';
                            } else {
                                echo '<li class="trend-neutral"><span class="trend-arrow">―</span> Same conversation volume as last month</li>';
                            }
                        }

                        if ( $urgent_cnt > 0 ) {
                            $has_trends = true;
                            $u_pct      = $total_conv > 0 ? round( $urgent_cnt / $total_conv * 100 ) : 0;
                            echo '<li class="trend-alert"><span class="trend-arrow">!</span> <strong>' . esc_html( $urgent_cnt ) . '</strong> urgent case' . ( $urgent_cnt > 1 ? 's' : '' ) . ' flagged (' . esc_html( $u_pct ) . '% of conversations)</li>';
                        }

                        $last_avg  = (float) $last_stats['avg_messages'];
                        if ( $avg_msgs > 0 && $last_avg > 0 ) {
                            $has_trends = true;
                            $msg_delta  = round( $avg_msgs - $last_avg, 1 );
                            if ( $msg_delta > 0.5 ) {
                                echo '<li class="trend-up"><span class="trend-arrow">▲</span> Conversations are longer this month (+' . esc_html( $msg_delta ) . ' msgs avg)</li>';
                            } elseif ( $msg_delta < -0.5 ) {
                                echo '<li class="trend-down"><span class="trend-arrow">▼</span> Conversations are shorter this month (' . esc_html( $msg_delta ) . ' msgs avg)</li>';
                            }
                        }

                        if ( ! empty( $topics ) ) {
                            $has_trends = true;
                            $top_topic  = array_key_first( $topics );
                            echo '<li class="trend-neutral"><span class="trend-arrow">★</span> Top topic this month: <strong>' . esc_html( $top_topic ) . '</strong></li>';
                        }

                        if ( ! $has_trends ) {
                            echo '<li class="trend-neutral">Not enough data for trend analysis yet.</li>';
                        }
                        ?>
                    </ul>
                </div>

            </div><!-- .seedmore-monthly-cols -->

            <!-- Most Used Response Types -->
            <?php if ( ! empty( $resp_types ) ) : ?>
            <div class="seedmore-monthly-responses">
                <h3 class="seedmore-monthly-subtitle">Most Used Responses</h3>
                <p class="seedmore-monthly-desc">Response patterns identified in chatbot messages this month.</p>
                <?php $max_r = max( $resp_types ); ?>
                <ul class="seedmore-kw-list">
                    <?php foreach ( $resp_types as $type => $count ) :
                        $bar_pct = $max_r > 0 ? round( $count / $max_r * 100 ) : 0;
                        ?>
                        <li class="seedmore-kw-item">
                            <span class="seedmore-kw-name"><?php echo esc_html( $type ); ?></span>
                            <span class="seedmore-kw-bar-wrap">
                                <span class="seedmore-kw-bar" style="width:<?php echo esc_attr( $bar_pct ); ?>%"></span>
                            </span>
                            <span class="seedmore-kw-count"><?php echo esc_html( $count ); ?> response<?php echo $count !== 1 ? 's' : ''; ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <?php endif; // end if $total_conv === 0 ?>
        </div><!-- .seedmore-monthly-summary -->
        <?php
    }

    // ── Tab: Chatbot ───────────────────────────────────────────

    private function render_tab_chatbot() {
        $opts            = wp_parse_args( get_option( 'seedmore_settings', [] ), Seedmore_Settings::defaults() );
        $is_popup        = $opts['window_mode'] === 'popup';
        $provider_labels = [
            'openai_assistants' => 'OpenAI Assistants',
            'openai'            => 'OpenAI',
            'anthropic'         => 'Anthropic',
            'custom'            => 'Custom',
        ];
        ?>
        <div class="seedmore-chatbot-wrap">

            <!-- Top bar -->
            <div class="seedmore-chatbot-topbar">
                <div class="seedmore-shortcode-box">
                    <span class="dashicons dashicons-clipboard"></span>
                    <code id="seedmore-sc-text">[seedmore]</code>
                    <button type="button" class="seedmore-copy-btn" id="seedmore-copy-sc">Copy</button>
                </div>
                <label class="seedmore-site-wide-label">
                    <span>Add to all pages:</span>
                    <span class="seedmore-toggle-wrap">
                        <input type="checkbox" id="seedmore-site-wide-toggle" <?php checked( $is_popup ); ?>>
                        <span class="seedmore-toggle-track"><span class="seedmore-toggle-thumb"></span></span>
                    </span>
                    <span class="seedmore-site-wide-hint" id="seedmore-site-wide-hint"><?php echo $is_popup ? 'On all pages' : 'Off'; ?></span>
                </label>
            </div>

            <!-- Two-column layout -->
            <div class="seedmore-chatbot-main">

                <!-- Left: accordion form -->
                <div class="seedmore-chatbot-config">
                    <form method="post" action="options.php" id="seedmore-chatbot-form">
                        <?php settings_fields( 'seedmore_settings_group' ); ?>

                        <!-- Hidden pass-through fields not shown in this tab -->
                        <input type="hidden" name="seedmore_settings[enable_code_highlight]" value="<?php echo $opts['enable_code_highlight'] ? '1' : ''; ?>">
                        <input type="hidden" name="seedmore_settings[api_url]"               value="<?php echo esc_url( $opts['api_url'] ); ?>">
                        <input type="hidden" name="seedmore_settings[window_mode]"  id="seedmore-window-mode-input" value="<?php echo esc_attr( $opts['window_mode'] ); ?>">
                        <!-- provider managed by the Environment selector in AI Model accordion -->
                        <input type="hidden" name="seedmore_settings[api_key]"               value="<?php echo esc_attr( ! empty( $opts['api_key'] ) ? '••••••' . substr( $opts['api_key'], -4 ) : '' ); ?>">
                        <input type="hidden" name="seedmore_settings[openai_assistant_id]"   value="<?php echo esc_attr( $opts['openai_assistant_id'] ); ?>">

                        <!-- ① Chatbot -->
                        <details class="seedmore-accordion" open>
                            <summary>
                                <span class="seedmore-acc-title">Chatbot</span>
                                <span class="seedmore-acc-meta"><?php echo esc_html( $opts['bot_name'] ); ?></span>
                                <span class="seedmore-acc-icon">−</span>
                            </summary>
                            <div class="seedmore-acc-body">
                                <div class="seedmore-field-row">
                                    <label>Bubble Text</label>
                                    <input type="text" name="seedmore_settings[bubble_text]" value="<?php echo esc_attr( $opts['bubble_text'] ); ?>" class="regular-text">
                                </div>
                                <div class="seedmore-field-row">
                                    <label>Show Bubble</label>
                                    <label><input type="checkbox" name="seedmore_settings[show_icon_bubble]" value="1" <?php checked( $opts['show_icon_bubble'] ); ?>> Show text bubble next to button</label>
                                </div>
                            </div>
                        </details>

                        <!-- ② AI Model -->
                        <details class="seedmore-accordion">
                            <summary>
                                <span class="seedmore-acc-title">AI Model</span>
                                <span class="seedmore-acc-meta"><?php echo esc_html( $provider_labels[ $opts['provider'] ] ?? $opts['provider'] ); ?>, <?php echo esc_html( $opts['model'] ); ?></span>
                                <span class="seedmore-acc-icon">+</span>
                            </summary>
                            <div class="seedmore-acc-body">
                                <?php
                                $all_models = [
                                    'openai' => [
                                        [ 'id' => 'gpt-4.1',             'name' => 'GPT-4.1',             'latest' => true  ],
                                        [ 'id' => 'gpt-4.1-mini',        'name' => 'GPT-4.1 mini'                           ],
                                        [ 'id' => 'gpt-4.1-nano',        'name' => 'GPT-4.1 nano'                           ],
                                        [ 'id' => 'gpt-4o',              'name' => 'GPT-4o'                                 ],
                                        [ 'id' => 'gpt-4o-mini',         'name' => 'GPT-4o mini'                            ],
                                        [ 'id' => 'o4-mini',             'name' => 'o4-mini'                                ],
                                        [ 'id' => 'o3',                  'name' => 'o3'                                     ],
                                        [ 'id' => 'o3-mini',             'name' => 'o3-mini'                                ],
                                        [ 'id' => 'o1',                  'name' => 'o1'                                     ],
                                        [ 'id' => 'o1-mini',             'name' => 'o1-mini'                                ],
                                        [ 'id' => 'gpt-4-turbo',         'name' => 'GPT-4 Turbo'                            ],
                                        [ 'id' => 'gpt-4',               'name' => 'GPT-4'                                  ],
                                        [ 'id' => 'gpt-3.5-turbo',       'name' => 'GPT-3.5 Turbo'                          ],
                                    ],
                                    'openai_assistants' => [
                                        [ 'id' => 'gpt-4.1',             'name' => 'GPT-4.1',             'latest' => true  ],
                                        [ 'id' => 'gpt-4.1-mini',        'name' => 'GPT-4.1 mini'                           ],
                                        [ 'id' => 'gpt-4.1-nano',        'name' => 'GPT-4.1 nano'                           ],
                                        [ 'id' => 'gpt-4o',              'name' => 'GPT-4o'                                 ],
                                        [ 'id' => 'gpt-4o-mini',         'name' => 'GPT-4o mini'                            ],
                                        [ 'id' => 'gpt-4-turbo',         'name' => 'GPT-4 Turbo'                            ],
                                    ],
                                    'anthropic' => [
                                        [ 'id' => 'claude-opus-4-7',              'name' => 'Claude Opus 4.7',       'latest' => true ],
                                        [ 'id' => 'claude-sonnet-4-6',            'name' => 'Claude Sonnet 4.6'               ],
                                        [ 'id' => 'claude-haiku-4-5-20251001',    'name' => 'Claude Haiku 4.5'                ],
                                        [ 'id' => 'claude-3-5-sonnet-20241022',   'name' => 'Claude 3.5 Sonnet'               ],
                                        [ 'id' => 'claude-3-5-haiku-20241022',    'name' => 'Claude 3.5 Haiku'                ],
                                        [ 'id' => 'claude-3-opus-20240229',       'name' => 'Claude 3 Opus'                   ],
                                        [ 'id' => 'claude-3-sonnet-20240229',     'name' => 'Claude 3 Sonnet'                 ],
                                        [ 'id' => 'claude-3-haiku-20240307',      'name' => 'Claude 3 Haiku'                  ],
                                    ],
                                    'custom' => [],
                                ];
                                $current_provider = $opts['provider'];
                                $current_model    = $opts['model'];
                                $provider_list    = $all_models[ $current_provider ] ?? [];
                                $known_ids        = array_column( $provider_list, 'id' );
                                $is_custom_model  = 'custom' === $current_provider || ( ! empty( $current_model ) && ! in_array( $current_model, $known_ids, true ) );
                                $display_name     = $current_model ?: 'None';
                                foreach ( $provider_list as $m ) {
                                    if ( $m['id'] === $current_model ) { $display_name = $m['name']; break; }
                                }
                                ?>
                                <!-- hidden value submitted with form -->
                                <input type="hidden" name="seedmore_settings[model]" id="sma-model-value"
                                       value="<?php echo esc_attr( $current_model ); ?>">

                                <div class="seedmore-env-model-row">
                                    <!-- Environment -->
                                    <div class="seedmore-env-col">
                                        <label class="seedmore-env-label">Environment:</label>
                                        <select name="seedmore_settings[provider]" id="sma-env-select" class="seedmore-env-select">
                                            <option value="openai_assistants" <?php selected( $current_provider, 'openai_assistants' ); ?>>OpenAI Assistants</option>
                                            <option value="openai"            <?php selected( $current_provider, 'openai' ); ?>>OpenAI</option>
                                            <option value="anthropic"         <?php selected( $current_provider, 'anthropic' ); ?>>Claude</option>
                                            <option value="custom"            <?php selected( $current_provider, 'custom' ); ?>>Custom</option>
                                        </select>
                                    </div>

                                    <!-- Model searchable dropdown -->
                                    <div class="seedmore-model-col" id="sma-model-col">
                                        <label class="seedmore-env-label">Model:</label>
                                        <?php if ( $is_custom_model ) : ?>
                                        <input type="text" id="sma-model-custom-text" class="regular-text sma-model-custom-text"
                                               placeholder="Enter model ID"
                                               value="<?php echo esc_attr( $current_model ); ?>"
                                               oninput="document.getElementById('sma-model-value').value=this.value">
                                        <?php else : ?>
                                        <div class="sma-dd" id="sma-model-dd">
                                            <button type="button" class="sma-dd-trigger" id="sma-dd-trigger">
                                                <span id="sma-dd-label"><?php echo esc_html( $display_name ); ?></span>
                                                <svg width="12" height="12" viewBox="0 0 12 12" fill="none"><path d="M2 4l4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                            </button>
                                            <div class="sma-dd-panel" id="sma-dd-panel" style="display:none">
                                                <div class="sma-dd-search-wrap">
                                                    <input type="text" class="sma-dd-search" id="sma-dd-search" placeholder="Search...">
                                                </div>
                                                <div class="sma-dd-list" id="sma-dd-list">
                                                    <?php foreach ( $provider_list as $m ) : ?>
                                                    <label class="sma-dd-item<?php echo $m['id'] === $current_model ? ' is-selected' : ''; ?>"
                                                           data-value="<?php echo esc_attr( $m['id'] ); ?>"
                                                           data-name="<?php echo esc_attr( $m['name'] ); ?>">
                                                        <span class="sma-dd-radio"></span>
                                                        <span class="sma-dd-item-name"><?php echo esc_html( $m['name'] ); ?></span>
                                                        <?php if ( ! empty( $m['latest'] ) ) : ?>
                                                        <span class="sma-dd-badge-latest">LATEST</span>
                                                        <?php endif; ?>
                                                    </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <?php echo '<script>var SMA_ALL_MODELS=' . wp_json_encode( $all_models ) . ';</script>'; ?>
                                <script>
                                (function(){
                                    var modelValue  = document.getElementById('sma-model-value');
                                    var envSel      = document.getElementById('sma-env-select');
                                    var modelCol    = document.getElementById('sma-model-col');
                                    var ddTrigger   = document.getElementById('sma-dd-trigger');
                                    var ddPanel     = document.getElementById('sma-dd-panel');
                                    var ddLabel     = document.getElementById('sma-dd-label');
                                    var ddSearch    = document.getElementById('sma-dd-search');
                                    var ddList      = document.getElementById('sma-dd-list');

                                    // ── Toggle panel ──────────────────────
                                    if (ddTrigger) {
                                        ddTrigger.addEventListener('click', function(e) {
                                            e.stopPropagation();
                                            var open = ddPanel.style.display !== 'none';
                                            ddPanel.style.display = open ? 'none' : 'block';
                                            if (!open && ddSearch) { ddSearch.value = ''; filterItems(''); ddSearch.focus(); }
                                        });
                                    }
                                    document.addEventListener('click', function(e) {
                                        if (ddPanel && !ddPanel.contains(e.target) && e.target !== ddTrigger) {
                                            ddPanel.style.display = 'none';
                                        }
                                    });

                                    // ── Search ────────────────────────────
                                    if (ddSearch) {
                                        ddSearch.addEventListener('input', function() { filterItems(ddSearch.value); });
                                    }
                                    function filterItems(q) {
                                        if (!ddList) return;
                                        q = q.toLowerCase();
                                        ddList.querySelectorAll('.sma-dd-item').forEach(function(item) {
                                            item.style.display = item.dataset.name.toLowerCase().includes(q) ? '' : 'none';
                                        });
                                    }

                                    // ── Select item ───────────────────────
                                    if (ddList) {
                                        ddList.addEventListener('click', function(e) {
                                            var item = e.target.closest('.sma-dd-item');
                                            if (!item) return;
                                            ddList.querySelectorAll('.sma-dd-item').forEach(function(i) { i.classList.remove('is-selected'); });
                                            item.classList.add('is-selected');
                                            modelValue.value = item.dataset.value;
                                            if (ddLabel) ddLabel.textContent = item.dataset.name;
                                            ddPanel.style.display = 'none';
                                        });
                                    }

                                    // ── Rebuild on env change ─────────────
                                    function buildDropdown(models, selectedId) {
                                        if (!modelCol) return;
                                        var label = modelCol.querySelector('.seedmore-env-label');
                                        if (models.length === 0) {
                                            modelCol.innerHTML = '';
                                            if (label) modelCol.appendChild(label);
                                            var txt = document.createElement('input');
                                            txt.type = 'text'; txt.className = 'regular-text sma-model-custom-text';
                                            txt.placeholder = 'Enter model ID'; txt.value = selectedId || '';
                                            txt.addEventListener('input', function() { modelValue.value = txt.value; });
                                            modelCol.appendChild(txt);
                                            return;
                                        }
                                        var firstName = models[0].name;
                                        models.forEach(function(m) { if (m.id === selectedId) firstName = m.name; });

                                        var html = '<div class="sma-dd" id="sma-model-dd">'
                                            + '<button type="button" class="sma-dd-trigger" id="sma-dd-trigger"><span id="sma-dd-label">' + escH(firstName) + '</span>'
                                            + '<svg width="12" height="12" viewBox="0 0 12 12" fill="none"><path d="M2 4l4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg></button>'
                                            + '<div class="sma-dd-panel" id="sma-dd-panel" style="display:none">'
                                            + '<div class="sma-dd-search-wrap"><input type="text" class="sma-dd-search" id="sma-dd-search" placeholder="Search..."></div>'
                                            + '<div class="sma-dd-list" id="sma-dd-list">';

                                        models.forEach(function(m) {
                                            var sel = (m.id === selectedId || (!selectedId && m === models[0])) ? ' is-selected' : '';
                                            html += '<label class="sma-dd-item' + sel + '" data-value="' + escH(m.id) + '" data-name="' + escH(m.name) + '">'
                                                + '<span class="sma-dd-radio"></span>'
                                                + '<span class="sma-dd-item-name">' + escH(m.name) + '</span>'
                                                + (m.latest ? '<span class="sma-dd-badge-latest">LATEST</span>' : '')
                                                + '</label>';
                                        });
                                        html += '</div></div></div>';

                                        var existingLabel = modelCol.querySelector('.seedmore-env-label');
                                        modelCol.innerHTML = '';
                                        if (existingLabel) modelCol.appendChild(existingLabel);
                                        var wrapper = document.createElement('div');
                                        wrapper.innerHTML = html;
                                        while (wrapper.firstChild) modelCol.appendChild(wrapper.firstChild);

                                        if (!selectedId) modelValue.value = models[0].id;
                                        reinitDD();
                                    }

                                    function reinitDD() {
                                        ddTrigger = document.getElementById('sma-dd-trigger');
                                        ddPanel   = document.getElementById('sma-dd-panel');
                                        ddLabel   = document.getElementById('sma-dd-label');
                                        ddSearch  = document.getElementById('sma-dd-search');
                                        ddList    = document.getElementById('sma-dd-list');

                                        if (ddTrigger) {
                                            ddTrigger.addEventListener('click', function(e) {
                                                e.stopPropagation();
                                                var open = ddPanel.style.display !== 'none';
                                                ddPanel.style.display = open ? 'none' : 'block';
                                                if (!open && ddSearch) { ddSearch.value = ''; filterItems(''); ddSearch.focus(); }
                                            });
                                        }
                                        if (ddSearch) {
                                            ddSearch.addEventListener('input', function() { filterItems(ddSearch.value); });
                                        }
                                        if (ddList) {
                                            ddList.addEventListener('click', function(e) {
                                                var item = e.target.closest('.sma-dd-item');
                                                if (!item) return;
                                                ddList.querySelectorAll('.sma-dd-item').forEach(function(i) { i.classList.remove('is-selected'); });
                                                item.classList.add('is-selected');
                                                modelValue.value = item.dataset.value;
                                                if (ddLabel) ddLabel.textContent = item.dataset.name;
                                                ddPanel.style.display = 'none';
                                            });
                                        }
                                    }

                                    if (envSel) {
                                        envSel.addEventListener('change', function() {
                                            var env = envSel.value;
                                            var models = (SMA_ALL_MODELS[env] || []).map(function(m) { return m; });
                                            buildDropdown(models, '');
                                            modelValue.value = models.length ? models[0].id : '';
                                        });
                                    }

                                    function escH(s) { return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
                                })();
                                </script>
                                <div class="seedmore-field-row">
                                    <label>Temperature</label>
                                    <input type="number" name="seedmore_settings[temperature]" value="<?php echo esc_attr( $opts['temperature'] ); ?>" step="0.1" min="0" max="2" style="width:80px;">
                                </div>
                                <div class="seedmore-field-row">
                                    <label>Max Tokens</label>
                                    <input type="number" name="seedmore_settings[max_tokens]" value="<?php echo esc_attr( $opts['max_tokens'] ); ?>" min="100" max="128000" style="width:120px;">
                                </div>
                                <p class="description" style="margin:.5em 0 0;font-size:.8em;">Provider &amp; API key are managed in <a href="<?php echo esc_url( admin_url( 'admin.php?page=seedmore&tab=settings' ) ); ?>">Settings</a>.</p>
                            </div>
                        </details>

                        <!-- ③ Knowledge & Context -->
                        <details class="seedmore-accordion">
                            <summary>
                                <span class="seedmore-acc-title">Knowledge &amp; Context</span>
                                <span class="seedmore-acc-meta">System Prompt</span>
                                <span class="seedmore-acc-icon">+</span>
                            </summary>
                            <div class="seedmore-acc-body">
                                <div class="seedmore-field-row seedmore-field-row--full">
                                    <label>System Prompt</label>
                                    <textarea name="seedmore_settings[system_prompt]" rows="10" class="large-text"><?php echo esc_textarea( $opts['system_prompt'] ); ?></textarea>
                                    <p class="description">Not used with OpenAI Assistants — configure the prompt inside your Assistant in the OpenAI dashboard.</p>
                                </div>
                            </div>
                        </details>

                        <!-- ④ Thresholds -->
                        <details class="seedmore-accordion">
                            <summary>
                                <span class="seedmore-acc-title">Thresholds</span>
                                <span class="seedmore-acc-meta">Messages: <?php echo esc_html( $opts['rate_limit'] ?: '∞' ); ?>, Context: <?php echo esc_html( $opts['max_tokens'] ); ?></span>
                                <span class="seedmore-acc-icon">+</span>
                            </summary>
                            <div class="seedmore-acc-body">
                                <div class="seedmore-field-row">
                                    <label>Rate Limit</label>
                                    <input type="number" name="seedmore_settings[rate_limit]" value="<?php echo esc_attr( $opts['rate_limit'] ); ?>" min="0" max="1000" style="width:80px;">
                                    <span class="description">messages / hour per visitor (0 = unlimited)</span>
                                </div>
                                <div class="seedmore-field-row">
                                    <label>Max Input</label>
                                    <input type="number" name="seedmore_settings[max_input_length]" value="<?php echo esc_attr( $opts['max_input_length'] ); ?>" min="50" max="10000" style="width:100px;">
                                    <span class="description">characters</span>
                                </div>
                                <div class="seedmore-field-row">
                                    <label>Max History</label>
                                    <input type="number" name="seedmore_settings[max_history]" value="<?php echo esc_attr( $opts['max_history'] ); ?>" min="0" style="width:80px;">
                                    <span class="description">messages kept as context (0 = unlimited)</span>
                                </div>
                            </div>
                        </details>

                        <!-- ⑤ Appearance -->
                        <?php
                        $theme_labels = [ 'light' => 'Light', 'dark' => 'Dark' ];
                        $theme_label  = $theme_labels[ $opts['theme'] ] ?? ucfirst( $opts['theme'] );
                        $app_presets  = [ '🤖', '🦾', '🌱', '🌿', '💬', '🗨️', '👤', '🎓', '📚', '⚖️', '🦉', '🌳', '👩', '👨', '🧑', '👮', '🧑‍🏫', '👩‍💼', '👨‍💼', '🏫', '📖', '🎯', '💡', '⭐' ];
                        $ai_icon      = $opts['ai_avatar_icon'] ?? '';
                        $guest_icon   = $opts['guest_avatar_icon'] ?? '';
                        ?>
                        <details class="seedmore-accordion">
                            <summary>
                                <span class="seedmore-acc-title">Appearance</span>
                                <span class="seedmore-acc-meta"><?php echo esc_html( $theme_label ); ?>, <?php echo $is_popup ? 'Popup' : 'Inline'; ?></span>
                                <span class="seedmore-acc-icon">+</span>
                            </summary>
                            <div class="seedmore-acc-body">
                                <p class="description" style="margin:.3em 0 .8em;font-size:.82em;">Customize how the chatbot looks. The <strong>User Name</strong> field accepts placeholders: <code>{FIRST_NAME}</code>, <code>{LAST_NAME}</code>, <code>{DISPLAY_NAME}</code>, <code>{USER_LOGIN}</code>.</p>

                                <!-- Row 1: Theme, Popup, Full Screen, Copy Button -->
                                <div class="seedmore-app-row">
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Theme:</span>
                                        <select name="seedmore_settings[theme]">
                                            <option value="light" <?php selected( $opts['theme'], 'light' ); ?>>Light</option>
                                            <option value="dark"  <?php selected( $opts['theme'], 'dark' ); ?>>Dark</option>
                                        </select>
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Popup:</span>
                                        <label class="seedmore-sq-check-wrap" id="sma-popup-wrap">
                                            <input type="checkbox" id="sma-popup-chk" <?php checked( $is_popup ); ?>>
                                            <span class="seedmore-sq-check"></span>
                                        </label>
                                        <span class="seedmore-app-yes" id="sma-popup-yes" style="<?php echo $is_popup ? '' : 'opacity:0;'; ?>">Yes</span>
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Full Screen:</span>
                                        <label class="seedmore-sq-check-wrap">
                                            <input type="checkbox" name="seedmore_settings[show_full_screen]" value="1" class="sma-yes-chk" <?php checked( $opts['show_full_screen'] ); ?>>
                                            <span class="seedmore-sq-check"></span>
                                        </label>
                                        <span class="seedmore-app-yes" style="<?php echo $opts['show_full_screen'] ? '' : 'opacity:0;'; ?>">Yes</span>
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Copy Button:</span>
                                        <label class="seedmore-sq-check-wrap">
                                            <input type="checkbox" name="seedmore_settings[show_copy_button]" value="1" class="sma-yes-chk" <?php checked( $opts['show_copy_button'] ); ?>>
                                            <span class="seedmore-sq-check"></span>
                                        </label>
                                        <span class="seedmore-app-yes" style="<?php echo $opts['show_copy_button'] ? '' : 'opacity:0;'; ?>">Yes</span>
                                    </div>
                                </div>

                                <!-- Row 2: Header Subtitle, Max Height -->
                                <div class="seedmore-app-row">
                                    <div class="seedmore-app-cell seedmore-app-cell--grow">
                                        <span class="seedmore-app-label">Header Subtitle:</span>
                                        <input type="text" name="seedmore_settings[header_subtitle]" value="<?php echo esc_attr( $opts['header_subtitle'] ); ?>" class="regular-text">
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Max Height:</span>
                                        <input type="text" name="seedmore_settings[max_height]" value="<?php echo esc_attr( $opts['max_height'] ); ?>" placeholder="40vh" style="width:72px;">
                                    </div>
                                </div>

                                <!-- Row 3: Avatar (AI), AI Name, Start Sentence -->
                                <div class="seedmore-app-row">
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Avatar:</span>
                                        <label class="seedmore-sq-check-wrap">
                                            <input type="checkbox" name="seedmore_settings[show_ai_avatar]" value="1" class="sma-yes-chk" <?php checked( $opts['show_ai_avatar'] ); ?>>
                                            <span class="seedmore-sq-check"></span>
                                        </label>
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">AI Name:</span>
                                        <input type="text" name="seedmore_settings[bot_name]" value="<?php echo esc_attr( $opts['bot_name'] ); ?>" style="width:100px;">
                                    </div>
                                    <div class="seedmore-app-cell seedmore-app-cell--grow">
                                        <span class="seedmore-app-label">Start Sentence:</span>
                                        <textarea name="seedmore_settings[start_message]" rows="2" style="width:100%;resize:vertical;"><?php echo esc_textarea( $opts['start_message'] ); ?></textarea>
                                    </div>
                                </div>

                                <!-- AI Avatar picker -->
                                <div class="seedmore-avatar-section">
                                    <span class="seedmore-app-label">AI Avatar:</span>
                                    <div class="seedmore-avatar-picker">
                                        <div class="seedmore-avatar-options">
                                            <div class="seedmore-avatar-grid" id="sma-ai-grid">
                                                <?php foreach ( $app_presets as $icon ) : ?>
                                                    <button type="button" class="seedmore-avatar-item <?php echo $ai_icon === $icon ? 'selected' : ''; ?>"
                                                            data-grid="sma-ai-grid" data-input="sma-ai-input" data-preview="sma-ai-preview"
                                                            data-icon="<?php echo esc_attr( $icon ); ?>"><?php echo esc_html( $icon ); ?></button>
                                                <?php endforeach; ?>
                                            </div>
                                            <div class="seedmore-app-row" style="margin-top:6px;align-items:center;">
                                                <span class="seedmore-app-label" style="white-space:nowrap;">Custom Icon (URL or Emoticon):</span>
                                                <input type="text" name="seedmore_settings[ai_avatar_icon]" id="sma-ai-input"
                                                       value="<?php echo esc_attr( $ai_icon ); ?>" class="regular-text" placeholder="https://… or 🤖">
                                            </div>
                                        </div>
                                        <div class="seedmore-avatar-preview-box" id="sma-ai-preview">
                                            <?php if ( $ai_icon && filter_var( $ai_icon, FILTER_VALIDATE_URL ) ) : ?>
                                                <img src="<?php echo esc_url( $ai_icon ); ?>" alt="">
                                            <?php else : ?>
                                                <?php echo $ai_icon ? esc_html( $ai_icon ) : '👤'; ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <!-- Row 4: Avatar (User), User Name, Placeholder, Send, Clear -->
                                <div class="seedmore-app-row">
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Avatar:</span>
                                        <label class="seedmore-sq-check-wrap">
                                            <input type="checkbox" name="seedmore_settings[show_user_avatar]" value="1" class="sma-yes-chk" <?php checked( $opts['show_user_avatar'] ); ?>>
                                            <span class="seedmore-sq-check"></span>
                                        </label>
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">User Name:</span>
                                        <input type="text" name="seedmore_settings[user_name]" value="<?php echo esc_attr( $opts['user_name'] ); ?>" style="width:72px;">
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Placeholder:</span>
                                        <input type="text" name="seedmore_settings[placeholder]" value="<?php echo esc_attr( $opts['placeholder'] ); ?>" style="width:120px;">
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Send:</span>
                                        <input type="text" name="seedmore_settings[send_label]" value="<?php echo esc_attr( $opts['send_label'] ); ?>" style="width:56px;">
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Clear:</span>
                                        <input type="text" name="seedmore_settings[clear_label]" value="<?php echo esc_attr( $opts['clear_label'] ); ?>" style="width:56px;">
                                    </div>
                                </div>

                                <!-- Row 5: Avatar (Guest), Guest Name, Compliance Text -->
                                <div class="seedmore-app-row">
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Avatar:</span>
                                        <label class="seedmore-sq-check-wrap">
                                            <input type="checkbox" name="seedmore_settings[show_guest_avatar]" value="1" class="sma-yes-chk" <?php checked( $opts['show_guest_avatar'] ); ?>>
                                            <span class="seedmore-sq-check"></span>
                                        </label>
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Guest Name:</span>
                                        <input type="text" name="seedmore_settings[guest_name]" value="<?php echo esc_attr( $opts['guest_name'] ); ?>" style="width:80px;">
                                    </div>
                                    <div class="seedmore-app-cell seedmore-app-cell--grow">
                                    </div>
                                </div>

                                <!-- Guest Avatar picker -->
                                <div class="seedmore-avatar-section">
                                    <span class="seedmore-app-label">Guest Avatar:</span>
                                    <div class="seedmore-avatar-picker">
                                        <div class="seedmore-avatar-options">
                                            <div class="seedmore-avatar-grid" id="sma-guest-grid">
                                                <?php foreach ( $app_presets as $icon ) : ?>
                                                    <button type="button" class="seedmore-avatar-item <?php echo $guest_icon === $icon ? 'selected' : ''; ?>"
                                                            data-grid="sma-guest-grid" data-input="sma-guest-input" data-preview="sma-guest-preview"
                                                            data-icon="<?php echo esc_attr( $icon ); ?>"><?php echo esc_html( $icon ); ?></button>
                                                <?php endforeach; ?>
                                            </div>
                                            <div class="seedmore-app-row" style="margin-top:6px;align-items:center;">
                                                <span class="seedmore-app-label" style="white-space:nowrap;">Custom Icon (URL or Emoticon):</span>
                                                <input type="text" name="seedmore_settings[guest_avatar_icon]" id="sma-guest-input"
                                                       value="<?php echo esc_attr( $guest_icon ); ?>" class="regular-text" placeholder="https://… or 👤">
                                            </div>
                                        </div>
                                        <div class="seedmore-avatar-preview-box" id="sma-guest-preview">
                                            <?php if ( $guest_icon && filter_var( $guest_icon, FILTER_VALIDATE_URL ) ) : ?>
                                                <img src="<?php echo esc_url( $guest_icon ); ?>" alt="">
                                            <?php else : ?>
                                                <?php echo $guest_icon ? esc_html( $guest_icon ) : '👤'; ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <!-- Accent Color + Position -->
                                <div class="seedmore-app-row" style="margin-top:4px;">
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Accent Color:</span>
                                        <input type="color" name="seedmore_settings[accent_color]" value="<?php echo esc_attr( $opts['accent_color'] ); ?>">
                                    </div>
                                    <div class="seedmore-app-cell">
                                        <span class="seedmore-app-label">Position:</span>
                                        <select name="seedmore_settings[position]">
                                            <option value="bottom-right" <?php selected( $opts['position'], 'bottom-right' ); ?>>Bottom Right</option>
                                            <option value="bottom-left"  <?php selected( $opts['position'], 'bottom-left' ); ?>>Bottom Left</option>
                                        </select>
                                    </div>
                                </div>

                            </div>
                        </details>

                        <!-- ⑥ Features -->
                        <details class="seedmore-accordion">
                            <summary>
                                <span class="seedmore-acc-title">Features</span>
                                <span class="seedmore-acc-meta"><?php echo ( $opts['streaming'] ? 'Streaming' : '' ) . ( $opts['enable_markdown'] ? ', Markdown' : '' ); ?></span>
                                <span class="seedmore-acc-icon">+</span>
                            </summary>
                            <div class="seedmore-acc-body">
                                <div class="seedmore-field-row">
                                    <label>Streaming</label>
                                    <label><input type="checkbox" name="seedmore_settings[streaming]" value="1" <?php checked( $opts['streaming'] ); ?>> Real-time streaming responses</label>
                                </div>
                                <div class="seedmore-field-row">
                                    <label>Markdown</label>
                                    <label><input type="checkbox" name="seedmore_settings[enable_markdown]" value="1" <?php checked( $opts['enable_markdown'] ); ?>> Render Markdown in responses</label>
                                </div>
                                <div class="seedmore-field-row">
                                    <label>Save Conversations</label>
                                    <label><input type="checkbox" name="seedmore_settings[save_conversations]" value="1" <?php checked( $opts['save_conversations'] ); ?>> Store in database (required for Dashboard)</label>
                                </div>
                            </div>
                        </details>

                        <!-- ⑦ Legal & Compliance -->
                        <details class="seedmore-accordion" <?php echo ! empty( $opts['show_compliance'] ) ? 'open' : ''; ?>>
                            <summary>
                                <span class="seedmore-acc-title">Legal &amp; Compliance</span>
                                <span class="seedmore-acc-meta"><?php echo ! empty( $opts['show_compliance'] ) ? 'Warning enabled' : 'No warning'; ?></span>
                                <span class="seedmore-acc-icon"><?php echo ! empty( $opts['show_compliance'] ) ? '−' : '+'; ?></span>
                            </summary>
                            <div class="seedmore-acc-body">
                                <div class="seedmore-field-row">
                                    <label>Show Warning</label>
                                    <label>
                                        <input type="checkbox" name="seedmore_settings[show_compliance]" value="1" id="smc-show-compliance" <?php checked( $opts['show_compliance'] ); ?>>
                                        Show a disclaimer before the user can chat
                                    </label>
                                </div>
                                <div class="seedmore-field-row seedmore-field-row--full" id="smc-compliance-body" <?php echo empty( $opts['show_compliance'] ) ? 'style="display:none;"' : ''; ?>>
                                    <label>Warning Text</label>
                                    <textarea name="seedmore_settings[compliance_text]" rows="5" class="large-text" placeholder="By using this chatbot, you understand that…"><?php echo esc_textarea( $opts['compliance_text'] ); ?></textarea>
                                    <p class="description">Users must click "I Understand" before they can send messages. Shown once per browser session.</p>
                                </div>
                            </div>
                        </details>

                        <script>
                        (function () {
                            var chk  = document.getElementById('smc-show-compliance');
                            var body = document.getElementById('smc-compliance-body');
                            if (chk && body) {
                                chk.addEventListener('change', function () {
                                    body.style.display = chk.checked ? '' : 'none';
                                });
                            }
                        })();
                        </script>

                        <?php submit_button( 'Save Changes', 'primary', 'submit', true, [ 'style' => 'margin-top:1em;' ] ); ?>
                    </form>
                </div><!-- .seedmore-chatbot-config -->

                <!-- Right: live preview -->
                <div class="seedmore-chatbot-preview">
                    <p class="seedmore-preview-label">Chatbot: <strong><?php echo esc_html( $opts['bot_name'] ); ?></strong></p>
                    <div class="seedmore-preview-frame-wrap" id="seedmore-preview-frame-wrap">
                        <iframe
                            src="<?php echo esc_url( home_url( '/?seedmore_preview=1' ) ); ?>"
                            class="seedmore-preview-iframe"
                            id="seedmore-preview-iframe"
                            title="Chatbot Preview"
                            sandbox="allow-scripts allow-same-origin allow-forms allow-popups">
                        </iframe>
                    </div>
                    <p class="seedmore-preview-note">Save settings to reflect changes in the preview.</p>
                </div><!-- .seedmore-chatbot-preview -->

            </div><!-- .seedmore-chatbot-main -->
        </div><!-- .seedmore-chatbot-wrap -->

        <script>
        (function() {
            var modeInput = document.getElementById( 'seedmore-window-mode-input' );

            // Site-wide top-bar toggle
            var toggle = document.getElementById( 'seedmore-site-wide-toggle' );
            var hint   = document.getElementById( 'seedmore-site-wide-hint' );
            if ( toggle ) {
                toggle.addEventListener( 'change', function () {
                    var on = toggle.checked;
                    modeInput.value  = on ? 'popup' : 'inline';
                    hint.textContent = on ? 'On all pages' : 'Off';
                    var popupChk = document.getElementById('sma-popup-chk');
                    if ( popupChk ) { popupChk.checked = on; syncPopupYes(popupChk); }
                } );
            }

            // Appearance > Popup checkbox
            var popupChk = document.getElementById( 'sma-popup-chk' );
            function syncPopupYes( chk ) {
                var yes = document.getElementById('sma-popup-yes');
                if ( yes ) yes.style.opacity = chk.checked ? '1' : '0';
            }
            if ( popupChk ) {
                popupChk.addEventListener( 'change', function () {
                    modeInput.value = popupChk.checked ? 'popup' : 'inline';
                    if ( toggle ) { toggle.checked = popupChk.checked; }
                    if ( hint )   { hint.textContent = popupChk.checked ? 'On all pages' : 'Off'; }
                    syncPopupYes( popupChk );
                } );
            }

            // Generic "Yes" label toggle for other sq-checkboxes
            document.querySelectorAll( '.sma-yes-chk' ).forEach( function ( chk ) {
                chk.addEventListener( 'change', function () {
                    var yes = chk.closest( '.seedmore-app-cell' ).querySelector( '.seedmore-app-yes' );
                    if ( yes ) yes.style.opacity = chk.checked ? '1' : '0';
                } );
            } );

            // Avatar picker
            document.querySelectorAll( '.seedmore-avatar-item' ).forEach( function ( btn ) {
                btn.addEventListener( 'click', function () {
                    var gridId   = btn.dataset.grid;
                    var inputId  = btn.dataset.input;
                    var previewId= btn.dataset.preview;
                    var icon     = btn.dataset.icon;

                    document.querySelectorAll( '#' + gridId + ' .seedmore-avatar-item' ).forEach( function(b) { b.classList.remove('selected'); } );
                    btn.classList.add( 'selected' );

                    var input = document.getElementById( inputId );
                    if ( input ) { input.value = icon; }

                    updatePreview( previewId, icon );
                } );
            } );

            // Custom icon input live preview
            [ 'sma-ai-input', 'sma-guest-input' ].forEach( function ( id ) {
                var input = document.getElementById( id );
                if ( ! input ) return;
                var previewId = id.replace( '-input', '-preview' );
                input.addEventListener( 'input', function () {
                    updatePreview( previewId, input.value );
                } );
            } );

            function updatePreview( previewId, val ) {
                var box = document.getElementById( previewId );
                if ( ! box ) return;
                if ( val && ( val.startsWith('http') || val.startsWith('/') ) ) {
                    box.innerHTML = '<img src="' + val + '" alt="" style="max-width:100%;max-height:100%;border-radius:8px;object-fit:contain;">';
                } else {
                    box.textContent = val || '👤';
                }
            }

            // Copy shortcode
            document.getElementById( 'seedmore-copy-sc' ).addEventListener( 'click', function () {
                navigator.clipboard.writeText( '[seedmore]' ).then( function () {
                    var btn = document.getElementById( 'seedmore-copy-sc' );
                    btn.textContent = 'Copied!';
                    setTimeout( function () { btn.textContent = 'Copy'; }, 1500 );
                } );
            } );

            // Accordion icon toggle
            document.querySelectorAll( '.seedmore-accordion' ).forEach( function ( el ) {
                el.addEventListener( 'toggle', function () {
                    var icon = el.querySelector( '.seedmore-acc-icon' );
                    if ( icon ) icon.textContent = el.open ? '−' : '+';
                } );
            } );

            // Always show the chatbot preview — remove any "Popup is off" overlay
            var wrap = document.getElementById( 'seedmore-preview-frame-wrap' );
            if ( wrap ) {
                wrap.querySelectorAll( '.seedmore-preview-overlay' ).forEach( function ( el ) { el.remove(); } );
            }
        })();
        </script>
        <?php
    }

    // ── Tab: Conversations ─────────────────────────────────────

    // ── AJAX: get conversation detail ──────────────────────────

    public function ajax_get_conversation() {
        check_ajax_referer( 'seedmore_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );
        $id   = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
        $data = $id ? Seedmore_DB::get_conversation( $id ) : null;
        if ( ! $data ) wp_send_json_error( 'Not found', 404 );
        wp_send_json_success( $data );
    }

    public function ajax_delete_conversations() {
        check_ajax_referer( 'seedmore_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );
        $ids = isset( $_POST['ids'] ) ? array_map( 'intval', (array) $_POST['ids'] ) : [];
        foreach ( $ids as $id ) {
            if ( $id > 0 ) Seedmore_DB::delete_conversation( $id );
        }
        wp_send_json_success( [ 'deleted' => count( $ids ) ] );
    }

    public function ajax_archive_conversations() {
        check_ajax_referer( 'seedmore_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );

        $written = Seedmore_DB::archive_by_month();
        wp_send_json_success( [ 'months' => $written, 'count' => array_sum( $written ) ] );
    }

    public function ajax_search_conversations() {
        check_ajax_referer( 'seedmore_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );

        $query = sanitize_text_field( wp_unslash( $_POST['q'] ?? '' ) );
        if ( strlen( $query ) < 3 ) {
            wp_send_json_success( [ 'html' => '', 'count' => 0 ] );
        }

        $convs = Seedmore_DB::search_conversations_by_content( $query );

        ob_start();
        foreach ( $convs as $conv ) {
            $started  = strtotime( $conv['started_at'] );
            $updated  = strtotime( $conv['updated_at'] );
            $dur_secs = max( 0, $updated - $started );
            $dur_str  = $dur_secs < 60
                ? $dur_secs . 's'
                : ( $dur_secs < 3600
                    ? floor( $dur_secs / 60 ) . 'm ' . ( $dur_secs % 60 ) . 's'
                    : floor( $dur_secs / 3600 ) . 'h ' . floor( ( $dur_secs % 3600 ) / 60 ) . 'm' );

            $urgent    = 'urgent' === $conv['status'];
            $preview_f = mb_strimwidth( wp_strip_all_tags( $conv['preview_first'] ?? '' ), 0, 60, '…' );
            $preview_l = mb_strimwidth( wp_strip_all_tags( $conv['preview_last']  ?? '' ), 0, 60, '…' );
            $snippet   = $this->build_match_snippet( $conv['match_content'] ?? '', $query );

            $search_text = strtolower( implode( ' ', array_filter( [
                $conv['session_id'] ?? '', $conv['reference_id'] ?? '',
                $preview_f, $preview_l, date_i18n( 'M j Y', $started ), $conv['user_role'] ?? '',
            ] ) ) );
            ?>
            <tr class="seedmore-disc-row<?php echo $urgent ? ' is-urgent' : ''; ?>"
                data-id="<?php echo esc_attr( $conv['id'] ); ?>"
                data-month="<?php echo esc_attr( gmdate( 'Y-m', $started ) ); ?>"
                data-search="<?php echo esc_attr( $search_text ); ?>">
                <td onclick="event.stopPropagation()">
                    <input type="checkbox" class="seedmore-disc-check" value="<?php echo esc_attr( $conv['id'] ); ?>">
                </td>
                <td>
                    <span class="seedmore-disc-date"><?php echo esc_html( date_i18n( 'M j, Y', $started ) ); ?></span>
                    <span class="seedmore-disc-time"><?php echo esc_html( date_i18n( 'g:i A', $started ) ); ?></span>
                    <span class="seedmore-disc-duration"><?php echo esc_html( $dur_str ); ?></span>
                </td>
                <td>
                    <span class="seedmore-disc-user-name"><?php echo esc_html( ucfirst( $conv['user_role'] ?? 'guest' ) ); ?></span>
                    <?php if ( $conv['user_ip'] ) : ?>
                        <span class="seedmore-disc-user-ip"><?php echo esc_html( substr( $conv['user_ip'], 0, 12 ) . '…' ); ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ( $preview_f ) : ?>
                        <span class="seedmore-disc-preview-first"><?php echo esc_html( $preview_f ); ?></span>
                    <?php endif; ?>
                    <?php if ( $snippet ) : ?>
                        <span class="seedmore-disc-snippet"><?php echo $snippet; // pre-escaped with <mark> tags ?></span>
                    <?php elseif ( $preview_l ) : ?>
                        <span class="seedmore-disc-preview-last"><?php echo esc_html( $preview_l ); ?></span>
                    <?php endif; ?>
                    <?php if ( ! empty( $conv['reference_id'] ) ) : ?>
                        <span class="seedmore-disc-form-badge" title="<?php echo esc_attr( $conv['reference_id'] ); ?>">Form &#10003;</span>
                    <?php endif; ?>
                </td>
                <td>
                    <span class="seedmore-disc-msgcount"><?php echo esc_html( $conv['message_count'] ); ?></span>
                </td>
            </tr>
            <?php
        }
        $html = ob_get_clean();

        wp_send_json_success( [ 'html' => $html, 'count' => count( $convs ) ] );
    }

    private function build_match_snippet( string $content, string $query, int $context = 80 ): string {
        $plain = wp_strip_all_tags( $content );
        $pos   = stripos( $plain, $query );
        if ( $pos === false ) return '';

        $len   = strlen( $plain );
        $start = max( 0, $pos - $context );
        $end   = min( $len, $pos + strlen( $query ) + $context );
        $raw   = ( $start > 0 ? '…' : '' )
               . substr( $plain, $start, $end - $start )
               . ( $end < $len ? '…' : '' );

        // Escape the text, then re-wrap the match in <mark>
        $escaped  = esc_html( $raw );
        $mark_q   = preg_quote( esc_html( $query ), '/' );
        return preg_replace( '/(' . $mark_q . ')/i', '<mark>$1</mark>', $escaped );
    }

    // ── Tab: Knowledge ─────────────────────────────────────────

    private function render_tab_knowledge() {
        $docs     = Seedmore_DB::get_knowledge_docs();
        $provider = $this->settings->get( 'provider' );
        ?>

        <?php if ( ! empty( $_GET['uploaded'] ) ) : ?>
            <div class="notice notice-success is-dismissible"><p>Document uploaded and added to the knowledge base.</p></div>
        <?php endif; ?>
        <?php if ( ! empty( $_GET['deleted'] ) ) : ?>
            <div class="notice notice-success is-dismissible"><p>Document removed.</p></div>
        <?php endif; ?>
        <?php if ( ! empty( $_GET['error'] ) ) :
            $error_msgs = [
                'no_file'       => 'No file was selected.',
                'invalid_type'  => 'Invalid file type. Please upload a TXT, Markdown, or PDF file.',
                'upload_failed' => 'File could not be saved. Check that wp-content/uploads is writable.',
            ];
            $error_msg = $error_msgs[ sanitize_key( $_GET['error'] ) ] ?? 'An error occurred.';
            ?>
            <div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error_msg ); ?></p></div>
        <?php endif; ?>

        <?php if ( 'openai_assistants' === $provider ) : ?>
        <div class="notice notice-info">
            <p><strong>OpenAI Assistants mode:</strong> For large document collections, attach files directly to your Assistant's vector store in the <a href="https://platform.openai.com/assistants" target="_blank" rel="noopener">OpenAI dashboard</a> for built-in semantic search. Documents uploaded here are also injected as text context.</p>
        </div>
        <?php endif; ?>

        <div class="seedmore-knowledge-wrap">

            <div class="seedmore-knowledge-main">

                <!-- Document list -->
                <div class="seedmore-section">
                    <h2>Knowledge Base <span class="seedmore-count"><?php echo esc_html( count( $docs ) ); ?> document<?php echo count( $docs ) !== 1 ? 's' : ''; ?></span></h2>

                    <?php if ( empty( $docs ) ) : ?>
                        <p style="color:#888;">No documents yet. Upload files below to give the chatbot reference material.</p>
                    <?php else : ?>
                        <table class="widefat seedmore-table">
                            <thead>
                                <tr>
                                    <th>Title</th>
                                    <th>File</th>
                                    <th>Size</th>
                                    <th>Text Extracted</th>
                                    <th>Uploaded</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ( $docs as $doc ) :
                                $chars = (int) $doc['char_count'];
                                ?>
                                <tr>
                                    <td><strong><?php echo esc_html( $doc['title'] ); ?></strong></td>
                                    <td style="font-size:.85em;color:#666;"><?php echo esc_html( $doc['filename'] ); ?></td>
                                    <td><?php echo esc_html( size_format( (int) $doc['file_size'] ) ); ?></td>
                                    <td>
                                        <?php if ( $chars > 0 ) : ?>
                                            <span class="seedmore-badge seedmore-badge-active"><?php echo esc_html( number_format( $chars ) . ' chars' ); ?></span>
                                        <?php else : ?>
                                            <span class="seedmore-badge seedmore-badge-closed">No text — use OpenAI Assistants</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-size:.85em;color:#666;"><?php echo esc_html( $doc['created_at'] ); ?></td>
                                    <td>
                                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
                                              style="display:inline;"
                                              onsubmit="return confirm('Remove this document from the knowledge base?');">
                                            <input type="hidden" name="action" value="seedmore_delete_knowledge">
                                            <input type="hidden" name="knowledge_id" value="<?php echo esc_attr( $doc['id'] ); ?>">
                                            <?php wp_nonce_field( 'seedmore_delete_knowledge' ); ?>
                                            <button type="submit" class="button button-small seedmore-delete-btn">Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

                <!-- Upload form -->
                <div class="seedmore-section">
                    <h2>Upload Document</h2>
                    <p class="description" style="margin-bottom:1.2em;">Uploaded text is extracted and injected into every chatbot conversation as reference context. TXT and Markdown files work best; PDFs are supported for simple/uncompressed layouts.</p>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
                          enctype="multipart/form-data" class="seedmore-upload-form">
                        <input type="hidden" name="action" value="seedmore_upload_knowledge">
                        <?php wp_nonce_field( 'seedmore_upload_knowledge' ); ?>

                        <table class="form-table">
                            <tr>
                                <th><label for="knowledge_title">Title</label></th>
                                <td>
                                    <input type="text" name="knowledge_title" id="knowledge_title" class="regular-text"
                                           placeholder="Leave blank to use the filename">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="knowledge_file">File</label></th>
                                <td>
                                    <input type="file" name="knowledge_file" id="knowledge_file"
                                           accept=".txt,.md,.pdf" required>
                                    <p class="description">Accepted: <strong>.txt</strong>, <strong>.md</strong>, <strong>.pdf</strong></p>
                                </td>
                            </tr>
                        </table>

                        <p>
                            <button type="submit" class="button button-primary">Upload Document</button>
                        </p>
                    </form>
                </div>

            </div><!-- .seedmore-knowledge-main -->

            <!-- Side info -->
            <div class="seedmore-knowledge-sidebar">
                <div class="seedmore-section">
                    <h3>How It Works</h3>
                    <p>Documents you upload are extracted to plain text and automatically prepended to the chatbot's system context on every conversation.</p>
                    <ul style="padding-left:1.2em;line-height:1.7;">
                        <li><strong>TXT / Markdown</strong> — Full text extracted immediately.</li>
                        <li><strong>PDF</strong> — Works for simple layouts. Complex or scanned PDFs yield no text; use OpenAI Assistants' file search for those.</li>
                    </ul>
                    <p style="margin-top:.8em;font-size:.85em;color:#666;">Up to <strong>12,000 characters</strong> of knowledge content are injected per conversation. Documents are used in upload order.</p>
                </div>
                <div class="seedmore-section" style="margin-top:1em;">
                    <h3>Tips</h3>
                    <ul style="padding-left:1.2em;line-height:1.7;font-size:.9em;">
                        <li>Convert PDFs to TXT for best extraction results.</li>
                        <li>Keep documents focused — shorter, topical files inject more cleanly than full handbooks.</li>
                        <li>Remove outdated documents to free up context space.</li>
                    </ul>
                </div>
            </div><!-- .seedmore-knowledge-sidebar -->

        </div><!-- .seedmore-knowledge-wrap -->
        <?php
    }

    // ── Tab: Conversations ─────────────────────────────────────

    private function render_tab_conversations() {
        $total         = Seedmore_DB::count_conversations();
        $conversations = Seedmore_DB::get_conversations_with_previews( 0, 0 );
        $bot_name      = $this->settings->get( 'bot_name' ) ?: 'Seedmore';
        $default_start = '2000-01-01';
        $default_end   = gmdate( 'Y-m-d' );
        $all_months    = Seedmore_DB::get_available_months();
        $all_labels    = array_keys( Seedmore_DB::label_topic_map() );
        $conv_ids      = array_column( $conversations, 'id' );
        $labels_map    = Seedmore_DB::get_labels_for_conversations( array_map( 'intval', $conv_ids ) );
        ?>
        <div class="seedmore-disc-wrap">

            <!-- Top bar -->
            <div class="seedmore-disc-topbar">
                <div class="seedmore-disc-topbar-left">
                    <h2 class="seedmore-disc-title">
                        Discussions
                        <span class="seedmore-disc-count"><?php echo esc_html( $total ); ?> total</span>
                    </h2>
                </div>
                <div class="seedmore-disc-topbar-search">
                    <input type="search" id="seedmore-disc-search"
                           placeholder="Search reference ID, session, preview…"
                           autocomplete="off">
                    <span class="seedmore-disc-search-count"></span>
                </div>
                <div class="seedmore-disc-topbar-actions">
                    <button class="button seedmore-disc-refresh-btn">&#8635; Refresh</button>
                    <button class="button seedmore-disc-delete-btn" disabled>Delete Selected</button>
                </div>
            </div>

            <!-- Two-column layout -->
            <div class="seedmore-disc-layout">

                <!-- Left: conversation list -->
                <div class="seedmore-disc-list-panel">
                    <div class="seedmore-disc-list-header">
                        <span>All Discussions</span>
                        <span class="seedmore-disc-selected-label" style="display:none;">1 selected</span>
                        <div class="seedmore-disc-filters">
                            <select id="seedmore-disc-label-filter" class="seedmore-disc-month-select">
                                <option value="">All labels</option>
                                <?php foreach ( $all_labels as $lbl ) : ?>
                                    <option value="<?php echo esc_attr( $lbl ); ?>"><?php echo esc_html( $lbl ); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ( ! empty( $all_months ) ) : ?>
                            <select id="seedmore-disc-month-filter" class="seedmore-disc-month-select">
                                <option value="">All months</option>
                                <?php foreach ( $all_months as $ym ) : ?>
                                    <option value="<?php echo esc_attr( $ym ); ?>"><?php echo esc_html( gmdate( 'F Y', strtotime( $ym . '-01' ) ) ); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="seedmore-disc-scroll">
                        <?php if ( empty( $conversations ) ) : ?>
                            <p style="padding:1.5em;color:#888;text-align:center;">No conversations yet.</p>
                        <?php else : ?>
                        <table class="seedmore-disc-table">
                            <thead>
                                <tr>
                                    <th style="width:28px;"><input type="checkbox" class="seedmore-disc-check-all" title="Select all"></th>
                                    <th>Time</th>
                                    <th>User</th>
                                    <th>Preview</th>
                                    <th style="width:32px;">#</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ( $conversations as $conv ) :
                                $started   = strtotime( $conv['started_at'] );
                                $updated   = strtotime( $conv['updated_at'] );
                                $dur_secs  = max( 0, $updated - $started );
                                $dur_str   = $dur_secs < 60
                                    ? $dur_secs . 's'
                                    : ( $dur_secs < 3600
                                        ? floor( $dur_secs / 60 ) . 'm ' . ( $dur_secs % 60 ) . 's'
                                        : floor( $dur_secs / 3600 ) . 'h ' . floor( ( $dur_secs % 3600 ) / 60 ) . 'm' );
                                $urgent      = 'urgent' === $conv['status'];
                                $preview_f   = mb_strimwidth( wp_strip_all_tags( $conv['preview_first'] ?? '' ), 0, 60, '…' );
                                $preview_l   = mb_strimwidth( wp_strip_all_tags( $conv['preview_last']  ?? '' ), 0, 60, '…' );
                                $row_labels  = $labels_map[ (int) $conv['id'] ] ?? [];
                                $labels_data = implode( '|', $row_labels );
                                ?>
                                <?php
                                $search_text = implode( ' ', array_filter( [
                                    $conv['session_id']   ?? '',
                                    $conv['reference_id'] ?? '',
                                    $preview_f,
                                    $preview_l,
                                    date_i18n( 'M j Y', $started ),
                                    $conv['user_role'] ?? '',
                                    implode( ' ', $row_labels ),
                                ] ) );
                                ?>
                                <tr class="seedmore-disc-row<?php echo $urgent ? ' is-urgent' : ''; ?>"
                                    data-id="<?php echo esc_attr( $conv['id'] ); ?>"
                                    data-month="<?php echo esc_attr( gmdate( 'Y-m', $started ) ); ?>"
                                    data-labels="<?php echo esc_attr( $labels_data ); ?>"
                                    data-search="<?php echo esc_attr( strtolower( $search_text ) ); ?>">
                                    <td onclick="event.stopPropagation()">
                                        <input type="checkbox" class="seedmore-disc-check" value="<?php echo esc_attr( $conv['id'] ); ?>">
                                    </td>
                                    <td>
                                        <span class="seedmore-disc-date"><?php echo esc_html( date_i18n( 'M j, Y', $started ) ); ?></span>
                                        <span class="seedmore-disc-time"><?php echo esc_html( date_i18n( 'g:i A', $started ) ); ?></span>
                                        <span class="seedmore-disc-duration"><?php echo esc_html( $dur_str ); ?></span>
                                    </td>
                                    <td>
                                        <span class="seedmore-disc-user-name"><?php echo esc_html( ucfirst( $conv['user_role'] ?? 'guest' ) ); ?></span>
                                        <?php if ( $conv['user_ip'] ) : ?>
                                            <span class="seedmore-disc-user-ip"><?php echo esc_html( substr( $conv['user_ip'], 0, 12 ) . '…' ); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ( $preview_f ) : ?>
                                            <span class="seedmore-disc-preview-first"><?php echo esc_html( $preview_f ); ?></span>
                                        <?php endif; ?>
                                        <?php if ( $preview_l ) : ?>
                                            <span class="seedmore-disc-preview-last"><?php echo esc_html( $preview_l ); ?></span>
                                        <?php endif; ?>
                                        <?php if ( ! $preview_f && ! $preview_l ) : ?>
                                            <span class="seedmore-disc-preview-last">No messages stored</span>
                                        <?php endif; ?>
                                        <?php if ( ! empty( $conv['reference_id'] ) ) : ?>
                                            <span class="seedmore-disc-form-badge" title="<?php echo esc_attr( $conv['reference_id'] ); ?>">Form &#10003;</span>
                                        <?php endif; ?>
                                        <?php if ( ! empty( $row_labels ) ) : ?>
                                            <div class="seedmore-disc-label-chips">
                                                <?php foreach ( $row_labels as $lbl ) : ?>
                                                    <span class="seedmore-label-chip"><?php echo esc_html( $lbl ); ?></span>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="seedmore-disc-msgcount"><?php echo esc_html( $conv['message_count'] ); ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Right: detail panel -->
                <div class="seedmore-disc-detail-panel">
                    <div class="seedmore-disc-detail-header">Selected Discussion</div>
                    <div class="seedmore-disc-detail-empty">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" width="40" height="40" style="color:#ccc;margin-bottom:.5em"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                        <p>Select a discussion to view its messages.</p>
                    </div>
                    <div class="seedmore-disc-detail-content" style="display:none;">
                        <div class="seedmore-disc-detail-scroll" id="seedmore-disc-msgs"></div>
                        <div class="seedmore-disc-info">
                            <h4>Information</h4>
                            <table class="seedmore-disc-info-table" id="seedmore-disc-info-table"></table>
                        </div>
                        <div class="seedmore-disc-labels-section" id="seedmore-disc-labels-wrap"></div>
                        <div class="seedmore-disc-notes">
                            <h4>Internal Notes</h4>
                            <div class="seedmore-note-log" id="seedmore-disc-note-log"></div>
                            <div class="seedmore-note-add-row" style="margin-top:6px;">
                                <input type="text" class="seedmore-note-input" id="seedmore-disc-note-input" placeholder="Add a note…" maxlength="1000">
                                <button type="button" class="seedmore-note-btn button button-small" id="seedmore-disc-note-btn">Add</button>
                            </div>
                        </div>
                    </div>
                    <div class="seedmore-disc-detail-loading" style="display:none;">
                        <span class="spinner is-active" style="float:none;margin:0 auto;display:block;"></span>
                    </div>
                </div>
            </div>

            <!-- Import -->
            <div class="seedmore-section" style="margin-top:1.5em;">
                <h2>Import Conversations</h2>
                <?php if ( ! empty( $_GET['imported'] ) ) :
                    $n = (int) $_GET['imported'];
                    $s = ! empty( $_GET['skipped'] ) ? (int) $_GET['skipped'] : 0;
                    ?>
                    <div class="notice notice-success is-dismissible" style="margin:0 0 1em;">
                        <p><?php echo esc_html( $n . ' conversation' . ( $n !== 1 ? 's' : '' ) . ' imported successfully.' ); ?>
                        <?php if ( $s > 0 ) echo esc_html( " ({$s} skipped — missing or invalid messages)." ); ?></p>
                    </div>
                <?php endif; ?>
                <?php if ( ! empty( $_GET['import_error'] ) ) :
                    $errs = [
                        'no_file'      => 'No file was selected.',
                        'invalid_type' => 'File must be a .json file.',
                        'read_failed'  => 'Could not read the uploaded file.',
                        'invalid_json' => 'File is not valid JSON or is not a JSON array.',
                    ];
                    $msg = $errs[ sanitize_key( $_GET['import_error'] ) ] ?? 'An error occurred during import.';
                    ?>
                    <div class="notice notice-error is-dismissible" style="margin:0 0 1em;"><p><?php echo esc_html( $msg ); ?></p></div>
                <?php endif; ?>

                <p>Upload a <code>.json</code> file containing conversations from another chatbot. Each conversation and its messages will be saved to the dashboard and counted in analytics.</p>

                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="seedmore_import_json">
                    <?php wp_nonce_field( 'seedmore_import_json' ); ?>
                    <p>
                        <input type="file" name="import_file" accept=".json" required style="margin-right:8px;">
                        <button type="submit" class="button button-primary">Import Conversations</button>
                    </p>
                </form>

                <details style="margin-top:.8em;">
                    <summary style="cursor:pointer;font-size:.85em;color:#5B8C3E;font-weight:600;">Expected JSON format</summary>
                    <pre style="background:#f6f8f6;border:1px solid #dde8d5;border-radius:6px;padding:.8em 1em;font-size:.82em;margin:.6em 0 0;overflow-x:auto;">[
  {
    "started_at": "2025-01-15 10:30:00",
    "status": "active",
    "messages": [
      { "role": "user",      "content": "My son was suspended...", "created_at": "2025-01-15 10:30:00" },
      { "role": "assistant", "content": "Here are your rights...", "created_at": "2025-01-15 10:30:15" }
    ]
  }
]</pre>
                    <p class="description" style="margin-top:.4em;"><strong>Required:</strong> <code>messages[].role</code> (user or assistant) and <code>messages[].content</code>. All other fields are optional and default to sensible values.</p>
                </details>
            </div>

            <!-- Export -->
            <div class="seedmore-section" style="margin-top:1.5em;">
                <h2>Export CSV</h2>
                <p>Download all stored conversations for a date range.</p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="seedmore_export_csv">
                    <?php wp_nonce_field( 'seedmore_export_csv' ); ?>
                    <table class="form-table" style="max-width:500px;">
                        <tr>
                            <th><label for="export_start">Start Date</label></th>
                            <td><input type="date" name="export_start" id="export_start" value="<?php echo esc_attr( $default_start ); ?>"></td>
                        </tr>
                        <tr>
                            <th><label for="export_end">End Date</label></th>
                            <td><input type="date" name="export_end" id="export_end" value="<?php echo esc_attr( $default_end ); ?>"></td>
                        </tr>
                    </table>
                    <p><button type="submit" class="button button-primary">Export CSV</button></p>
                </form>
                <p class="description"><strong>Privacy note:</strong> Exported data may contain personal information. Handle in accordance with your privacy policy.</p>
            </div>

            <!-- Archives -->
            <div class="seedmore-section" style="margin-top:1.5em;">
                <h2>Conversation Archives</h2>
                <p>Snapshot all conversations to JSON, organised by month. Conversations stay visible in All Discussions — archiving does not remove them.</p>
                <button type="button" id="seedmore-archive-btn" class="button button-primary" style="margin-bottom:1.2em;">Archive Conversations</button>
                <span id="seedmore-archive-status" style="margin-left:.8em;font-size:.9em;color:#555;"></span>
                <?php
                $upload_dir    = wp_upload_dir();
                $archive_dir   = $upload_dir['basedir'] . '/seedmore/archives';
                $archive_files = is_dir( $archive_dir ) ? glob( $archive_dir . '/archive-????-??.json' ) : [];
                if ( ! empty( $archive_files ) ) {
                    rsort( $archive_files );
                    ?>
                    <table class="widefat striped" id="seedmore-archive-table" style="max-width:700px;">
                        <thead>
                            <tr>
                                <th>Month</th>
                                <th>Last archived</th>
                                <th>Conversations</th>
                                <th>Size</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $archive_files as $arch_path ) :
                            $arch_basename  = basename( $arch_path );
                            $arch_size      = (int) filesize( $arch_path );
                            $arch_size_str  = $arch_size > 1048576
                                ? round( $arch_size / 1048576, 1 ) . ' MB'
                                : round( $arch_size / 1024, 1 ) . ' KB';
                            $arch_json      = json_decode( file_get_contents( $arch_path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                            $arch_count     = is_array( $arch_json ) ? (int) ( $arch_json['conversation_count'] ?? 0 ) : '—';
                            $arch_ym        = $arch_json['month'] ?? preg_replace( '/^archive-(.+)\.json$/', '$1', $arch_basename );
                            $arch_label     = $arch_ym ? gmdate( 'F Y', strtotime( $arch_ym . '-01' ) ) : $arch_basename;
                            $arch_date      = is_array( $arch_json ) && ! empty( $arch_json['archived_at'] )
                                ? date_i18n( 'M j, Y g:i A', strtotime( $arch_json['archived_at'] ) )
                                : '—';
                            $dl_url   = wp_nonce_url(
                                admin_url( 'admin-post.php?action=seedmore_download_archive&file=' . rawurlencode( $arch_basename ) ),
                                'seedmore_download_archive'
                            );
                            $xl_url   = wp_nonce_url(
                                admin_url( 'admin-post.php?action=seedmore_download_archive_xlsx&file=' . rawurlencode( $arch_basename ) ),
                                'seedmore_download_archive'
                            );
                            ?>
                            <tr>
                                <td><strong><?php echo esc_html( $arch_label ); ?></strong></td>
                                <td><?php echo esc_html( $arch_date ); ?></td>
                                <td><?php echo esc_html( $arch_count ); ?></td>
                                <td><?php echo esc_html( $arch_size_str ); ?></td>
                                <td style="white-space:nowrap;">
                                    <a href="<?php echo esc_url( $dl_url ); ?>" class="button button-small">JSON</a>
                                    <a href="<?php echo esc_url( $xl_url ); ?>" class="button button-small" style="margin-left:4px;">Excel</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php
                } else {
                    echo '<p id="seedmore-archive-empty" style="color:#888;margin-top:.8em;">No archives yet. Click <strong>Archive Conversations</strong> to create monthly snapshots.</p>';
                }
                ?>
            </div>
        </div>

        <script>
        (function() {
            var nonce      = (typeof seedmoreAdminNonce !== 'undefined') ? seedmoreAdminNonce : '';
            var ajaxUrl    = (typeof seedmoreAjaxUrl   !== 'undefined') ? seedmoreAjaxUrl   : ajaxurl;
            var botName    = <?php echo wp_json_encode( $bot_name ); ?>;
            var allLabels  = <?php echo wp_json_encode( $all_labels ); ?>;
            var activeId   = null;

            var listPanel   = document.querySelector('.seedmore-disc-list-panel');
            var detailEmpty = document.querySelector('.seedmore-disc-detail-empty');
            var detailContent = document.querySelector('.seedmore-disc-detail-content');
            var detailLoading = document.querySelector('.seedmore-disc-detail-loading');
            var msgsEl      = document.getElementById('seedmore-disc-msgs');
            var infoTable   = document.getElementById('seedmore-disc-info-table');
            var labelsWrap  = document.getElementById('seedmore-disc-labels-wrap');
            var noteLog     = document.getElementById('seedmore-disc-note-log');
            var noteInput   = document.getElementById('seedmore-disc-note-input');
            var noteBtn     = document.getElementById('seedmore-disc-note-btn');
            var deleteBtn   = document.querySelector('.seedmore-disc-delete-btn');
            var selLabel    = document.querySelector('.seedmore-disc-selected-label');
            var checkAll    = document.querySelector('.seedmore-disc-check-all');
            var refreshBtn  = document.querySelector('.seedmore-disc-refresh-btn');
            var searchInput  = document.getElementById('seedmore-disc-search');
            var searchCount  = document.querySelector('.seedmore-disc-search-count');
            var monthFilter  = document.getElementById('seedmore-disc-month-filter');
            var labelFilter  = document.getElementById('seedmore-disc-label-filter');

            var originalTbody = '';
            var tbody = document.querySelector('.seedmore-disc-table tbody');
            if (tbody) originalTbody = tbody.innerHTML;
            var searchMode = 'local'; // 'local' | 'server'
            var searchTimer = null;

            function applyLocalFilter() {
                var q   = searchInput ? searchInput.value.trim().toLowerCase() : '';
                var mon = monthFilter ? monthFilter.value : '';
                var lbl = labelFilter ? labelFilter.value : '';
                var rows = document.querySelectorAll('.seedmore-disc-row');
                var visible = 0;
                rows.forEach(function(row) {
                    var matchSearch = !q || (row.dataset.search || '').indexOf(q) !== -1;
                    var matchMonth  = !mon || row.dataset.month === mon;
                    var matchLabel  = !lbl || (row.dataset.labels || '').split('|').indexOf(lbl) !== -1;
                    var show = matchSearch && matchMonth && matchLabel;
                    row.style.display = show ? '' : 'none';
                    if (show) visible++;
                });
                if (searchCount) {
                    if (q || mon || lbl) {
                        searchCount.textContent = visible + ' result' + (visible !== 1 ? 's' : '');
                        searchCount.style.display = 'inline';
                    } else {
                        searchCount.style.display = 'none';
                    }
                }
            }

            if (labelFilter) labelFilter.addEventListener('change', applyLocalFilter);

            function restoreOriginalRows() {
                if (tbody && originalTbody) {
                    tbody.innerHTML = originalTbody;
                    bindRows();
                }
                searchMode = 'local';
            }

            function doServerSearch(q) {
                if (searchCount) { searchCount.textContent = 'Searching…'; searchCount.style.display = 'inline'; }
                var fd = new FormData();
                fd.append('action', 'seedmore_search_conversations');
                fd.append('nonce',  nonce);
                fd.append('q',      q);
                fetch(ajaxUrl, { method: 'POST', body: fd })
                    .then(function(r) { return r.json(); })
                    .then(function(data) {
                        if (!data.success) return;
                        if (tbody) tbody.innerHTML = data.data.html || '<tr><td colspan="5" style="padding:1.2em;text-align:center;color:#888;">No conversations found matching that text.</td></tr>';
                        bindRows();
                        searchMode = 'server';
                        var n = data.data.count || 0;
                        if (searchCount) {
                            searchCount.textContent = n + ' result' + (n !== 1 ? 's' : '');
                            searchCount.style.display = 'inline';
                        }
                    })
                    .catch(function() {
                        if (searchCount) { searchCount.textContent = 'Search error.'; searchCount.style.display = 'inline'; }
                    });
            }

            // ── Search ─────────────────────────────────────────────
            if (searchInput) {
                searchInput.addEventListener('input', function() {
                    clearTimeout(searchTimer);
                    var q = searchInput.value.trim();
                    if (q.length === 0) {
                        restoreOriginalRows();
                        applyLocalFilter();
                    } else if (q.length < 3) {
                        if (searchMode === 'server') restoreOriginalRows();
                        applyLocalFilter();
                    } else {
                        searchTimer = setTimeout(function() { doServerSearch(q); }, 350);
                    }
                });
            }

            // ── Month filter ────────────────────────────────────────
            if (monthFilter) {
                monthFilter.addEventListener('change', function() {
                    if (searchMode === 'server') restoreOriginalRows();
                    applyLocalFilter();
                });
            }

            // ── Row click: load detail ──────────────────────────
            function bindRows() {
                document.querySelectorAll('.seedmore-disc-row').forEach(function(row) {
                    if (row._bound) return;
                    row._bound = true;
                    row.addEventListener('click', rowClickHandler);
                });
            }
            function rowClickHandler() {
                var row = this;
                    var id = row.dataset.id;
                    if (id === activeId) return;
                    activeId = id;

                    document.querySelectorAll('.seedmore-disc-row').forEach(function(r) {
                        r.classList.remove('is-selected');
                    });
                    row.classList.add('is-selected');

                    detailEmpty.style.display   = 'none';
                    detailContent.style.display = 'none';
                    detailLoading.style.display = 'block';

                    var fd = new FormData();
                    fd.append('action', 'seedmore_get_conversation');
                    fd.append('nonce',  nonce);
                    fd.append('id',     id);

                    fetch(ajaxUrl, { method: 'POST', body: fd })
                        .then(function(r) { return r.json(); })
                        .then(function(data) {
                            detailLoading.style.display = 'none';
                            if (!data.success) { detailEmpty.style.display = 'block'; return; }
                            renderDetail(data.data);
                            detailContent.style.display = 'block';
                        })
                        .catch(function() {
                            detailLoading.style.display = 'none';
                            detailEmpty.style.display   = 'block';
                        });
            }

            bindRows();

            function renderDetail(conv) {
                // Messages
                msgsEl.innerHTML = '';
                var msgs = conv.messages || [];
                if (!msgs.length) {
                    msgsEl.innerHTML = '<p style="padding:1em;color:#888;text-align:center;">No messages stored.</p>';
                } else {
                    msgs.forEach(function(msg) {
                        var isUser = msg.role === 'user';
                        var block  = document.createElement('div');
                        block.className = 'seedmore-disc-msg-block';
                        var hdr = document.createElement('div');
                        hdr.className = isUser ? 'seedmore-disc-msg-hdr-user' : 'seedmore-disc-msg-hdr-assistant';
                        hdr.textContent = isUser ? 'USER' : 'ASSISTANT';
                        var body = document.createElement('div');
                        body.className = 'seedmore-disc-msg-body';
                        body.textContent = msg.content;
                        block.appendChild(hdr);
                        block.appendChild(body);
                        msgsEl.appendChild(block);
                    });
                }

                // Information panel
                var started  = new Date(conv.started_at.replace(' ', 'T'));
                var updated  = new Date(conv.updated_at.replace(' ', 'T'));
                var durSecs  = Math.max(0, Math.floor((updated - started) / 1000));
                var durStr   = durSecs < 60
                    ? durSecs + 's'
                    : (durSecs < 3600
                        ? Math.floor(durSecs/60) + 'm ' + (durSecs%60) + 's'
                        : Math.floor(durSecs/3600) + 'h ' + Math.floor((durSecs%3600)/60) + 'm');

                var rows = [
                    ['Bot', botName],
                    ['Chat ID', '#' + conv.id],
                    ['Session', conv.session_id || '—'],
                    ['Thread', conv.thread_id  || '—'],
                    ['Status', conv.status || '—'],
                    ['Duration', durStr],
                    ['Messages', conv.message_count || (conv.messages ? conv.messages.length : 0)],
                    ['Created', conv.started_at],
                    ['Updated', conv.updated_at],
                ];

                if (conv.reference_id) {
                    rows.push(['Reference ID', conv.reference_id]);
                    rows.push(['Form Submitted', 'Yes']);
                }

                infoTable.innerHTML = rows.map(function(r) {
                    var isRef = r[0] === 'Reference ID';
                    var isForm = r[0] === 'Form Submitted';
                    var tdContent = isRef
                        ? '<strong>' + escHtml(String(r[1])) + '</strong>'
                        : isForm
                            ? '<span class="seedmore-form-yes-badge">&#10003; Yes</span>'
                            : escHtml(String(r[1]));
                    return '<tr><th>' + escHtml(r[0]) + '</th><td>' + tdContent + '</td></tr>';
                }).join('');

                // Labels
                renderLabels(conv.labels || [], conv.id);

                // Notes
                if (noteLog) {
                    noteLog.innerHTML = '';
                    var existingNotes = conv.admin_notes || [];
                    if (!existingNotes.length) {
                        noteLog.innerHTML = '<p class="seedmore-disc-notes-empty">No notes yet.</p>';
                    } else {
                        existingNotes.forEach(function(n) { noteLog.appendChild(buildNoteEntry(n)); });
                    }
                }
                if (noteInput) noteInput.value = '';
            }

            // ── Labels ──────────────────────────────────────────
            function renderLabels(labels, convId) {
                if (!labelsWrap) return;
                labelsWrap.innerHTML = '';
                var h4 = document.createElement('h4');
                h4.textContent = 'Labels';
                labelsWrap.appendChild(h4);

                var editor = document.createElement('div');
                editor.className = 'seedmore-label-editor';

                var chipsEl = document.createElement('div');
                chipsEl.className = 'seedmore-label-editor-chips';
                chipsEl.id = 'seedmore-disc-label-chips';
                labels.forEach(function(lbl) { chipsEl.appendChild(buildLabelChip(lbl)); });
                editor.appendChild(chipsEl);

                var addSel = document.createElement('select');
                addSel.className = 'seedmore-label-add-select';
                addSel.id = 'seedmore-disc-label-add-sel';
                refreshAddSelect(addSel, labels);
                addSel.addEventListener('change', function() {
                    var val = addSel.value;
                    if (!val) return;
                    var chips = document.getElementById('seedmore-disc-label-chips');
                    if (chips) chips.appendChild(buildLabelChip(val));
                    saveLabels();
                    refreshAddSelect(addSel, getCurrentLabels());
                });
                editor.appendChild(addSel);
                labelsWrap.appendChild(editor);
            }

            function buildLabelChip(lbl) {
                var chip = document.createElement('span');
                chip.className = 'seedmore-label-chip seedmore-label-chip--editor';
                chip.dataset.label = lbl;
                chip.appendChild(document.createTextNode(lbl + ' '));
                var x = document.createElement('button');
                x.type = 'button';
                x.className = 'seedmore-label-chip-remove';
                x.innerHTML = '&times;';
                x.addEventListener('click', function() {
                    chip.remove();
                    saveLabels();
                    var addSel = document.getElementById('seedmore-disc-label-add-sel');
                    if (addSel) refreshAddSelect(addSel, getCurrentLabels());
                });
                chip.appendChild(x);
                return chip;
            }

            function refreshAddSelect(sel, current) {
                sel.innerHTML = '';
                var ph = document.createElement('option');
                ph.value = '';
                ph.textContent = '+ add label';
                sel.appendChild(ph);
                allLabels.forEach(function(lbl) {
                    if (current.indexOf(lbl) === -1) {
                        var opt = document.createElement('option');
                        opt.value = lbl;
                        opt.textContent = lbl;
                        sel.appendChild(opt);
                    }
                });
                sel.style.display = (sel.options.length <= 1) ? 'none' : '';
                sel.value = '';
            }

            function getCurrentLabels() {
                var chips = document.querySelectorAll('#seedmore-disc-label-chips .seedmore-label-chip--editor');
                return Array.from(chips).map(function(c) { return c.dataset.label; });
            }

            function saveLabels() {
                var labels = getCurrentLabels();
                var row = document.querySelector('.seedmore-disc-row[data-id="' + activeId + '"]');
                if (row) {
                    row.dataset.labels = labels.join('|');
                    var listChips = row.querySelector('.seedmore-disc-label-chips');
                    if (listChips) {
                        listChips.innerHTML = labels.map(function(l) {
                            return '<span class="seedmore-label-chip">' + escHtml(l) + '</span>';
                        }).join('');
                    } else if (labels.length) {
                        var previewCell = row.cells[3];
                        if (previewCell) {
                            var newChips = document.createElement('div');
                            newChips.className = 'seedmore-disc-label-chips';
                            newChips.innerHTML = labels.map(function(l) {
                                return '<span class="seedmore-label-chip">' + escHtml(l) + '</span>';
                            }).join('');
                            previewCell.appendChild(newChips);
                        }
                    }
                    // Update data-search to include label text
                    var cur = row.dataset.search || '';
                    row.dataset.search = cur.replace(/\blabels?:.*/i, '') + ' ' + labels.join(' ').toLowerCase();
                }
                var fd = new FormData();
                fd.append('action', 'seedmore_update_conversation_labels');
                fd.append('nonce', nonce);
                fd.append('conversation_id', activeId);
                labels.forEach(function(l) { fd.append('labels[]', l); });
                fetch(ajaxUrl, { method: 'POST', body: fd });
            }

            function buildNoteEntry(n) {
                var date   = new Date(n.created_at.replace(' ', 'T'));
                var mon    = date.toLocaleString('en-US', {month:'short'});
                var day    = date.getDate();
                var meta   = mon + ' ' + day + ' · ' + n.author;
                var entry  = document.createElement('div');
                entry.className = 'seedmore-note-entry';
                entry.innerHTML =
                    '<span class="seedmore-note-meta">' + escHtml(meta) + '</span>' +
                    '<span class="seedmore-note-text">' + escHtml(n.note) + '</span>';
                return entry;
            }

            function escHtml(s) {
                return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
            }

            // ── Conversation notes ──────────────────────────────
            function submitConvNote() {
                if (!noteInput || !noteBtn || !activeId) return;
                var text = noteInput.value.trim();
                if (!text) return;
                noteBtn.disabled = true;
                var fd = new FormData();
                fd.append('action',          'seedmore_add_conversation_note');
                fd.append('nonce',           nonce);
                fd.append('conversation_id', activeId);
                fd.append('note',            text);
                fetch(ajaxUrl, { method: 'POST', body: fd })
                    .then(function(r) { return r.json(); })
                    .then(function(data) {
                        if (!data.success) return;
                        var emptyMsg = noteLog ? noteLog.querySelector('.seedmore-disc-notes-empty') : null;
                        if (emptyMsg) emptyMsg.remove();
                        if (noteLog) noteLog.appendChild(buildNoteEntry(data.data));
                        noteInput.value = '';
                    })
                    .finally(function() { noteBtn.disabled = false; });
            }

            if (noteBtn)   noteBtn.addEventListener('click', submitConvNote);
            if (noteInput) noteInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') { e.preventDefault(); submitConvNote(); }
            });

            // ── Checkboxes ──────────────────────────────────────
            function updateDeleteBtn() {
                var checked = document.querySelectorAll('.seedmore-disc-check:checked');
                var n = checked.length;
                deleteBtn.disabled = n === 0;
                if (selLabel) {
                    selLabel.style.display = n ? '' : 'none';
                    selLabel.textContent   = n + ' selected';
                }
            }

            if (checkAll) {
                checkAll.addEventListener('change', function() {
                    document.querySelectorAll('.seedmore-disc-check').forEach(function(c) {
                        c.checked = checkAll.checked;
                    });
                    updateDeleteBtn();
                });
            }

            document.querySelectorAll('.seedmore-disc-check').forEach(function(c) {
                c.addEventListener('change', updateDeleteBtn);
            });

            // ── Delete selected ─────────────────────────────────
            if (deleteBtn) {
                deleteBtn.addEventListener('click', function() {
                    var checked = document.querySelectorAll('.seedmore-disc-check:checked');
                    if (!checked.length) return;
                    if (!confirm('Delete ' + checked.length + ' conversation(s)? This cannot be undone.')) return;

                    var ids = Array.from(checked).map(function(c) { return c.value; });
                    var fd  = new FormData();
                    fd.append('action', 'seedmore_delete_conversations');
                    fd.append('nonce',  nonce);
                    ids.forEach(function(id) { fd.append('ids[]', id); });

                    deleteBtn.disabled = true;
                    fetch(ajaxUrl, { method: 'POST', body: fd })
                        .then(function(r) { return r.json(); })
                        .then(function(data) {
                            if (data.success) {
                                ids.forEach(function(id) {
                                    var row = document.querySelector('.seedmore-disc-row[data-id="' + id + '"]');
                                    if (row) row.remove();
                                    if (activeId === id) {
                                        activeId = null;
                                        detailContent.style.display = 'none';
                                        detailEmpty.style.display   = 'block';
                                    }
                                });
                                updateDeleteBtn();
                                var countEl = document.querySelector('.seedmore-disc-count');
                                if (countEl) {
                                    var cur = parseInt(countEl.textContent) || 0;
                                    countEl.textContent = Math.max(0, cur - ids.length) + ' total';
                                }
                            }
                        })
                        .catch(function() { deleteBtn.disabled = false; });
                });
            }

            // ── Refresh ─────────────────────────────────────────
            if (refreshBtn) {
                refreshBtn.addEventListener('click', function() {
                    window.location.reload();
                });
            }

            // ── Archive by month ────────────────────────────────
            var archiveBtn    = document.getElementById('seedmore-archive-btn');
            var archiveStatus = document.getElementById('seedmore-archive-status');
            if (archiveBtn) {
                archiveBtn.addEventListener('click', function() {
                    archiveBtn.disabled = true;
                    if (archiveStatus) archiveStatus.textContent = 'Archiving…';
                    var fd = new FormData();
                    fd.append('action', 'seedmore_archive_conversations');
                    fd.append('nonce',  nonce);
                    fetch(ajaxUrl, { method: 'POST', body: fd })
                        .then(function(r) { return r.json(); })
                        .then(function(data) {
                            archiveBtn.disabled = false;
                            if (data.success) {
                                var months = Object.keys(data.data.months || {});
                                if (archiveStatus) {
                                    archiveStatus.textContent = months.length
                                        ? 'Done — ' + months.length + ' month' + (months.length !== 1 ? 's' : '') + ' archived (' + data.data.count + ' conversations). Reload to see updated files.'
                                        : 'Nothing to archive.';
                                }
                            } else {
                                if (archiveStatus) archiveStatus.textContent = 'Error archiving. Please try again.';
                            }
                        })
                        .catch(function() {
                            archiveBtn.disabled = false;
                            if (archiveStatus) archiveStatus.textContent = 'Request failed.';
                        });
                });
            }
        })();
        </script>
        <?php
    }

    // ── Tab: Settings ──────────────────────────────────────────

    private function render_tab_settings() {
        $opts       = wp_parse_args( get_option( 'seedmore_settings', [] ), Seedmore_Settings::defaults() );
        $masked_key = ! empty( $opts['api_key'] ) ? '••••••••' . substr( $opts['api_key'], -4 ) : '';
        ?>
        <form method="post" action="options.php">
            <?php settings_fields( 'seedmore_settings_group' ); ?>

            <!-- Pass-through: all fields managed in the Chatbot tab -->
            <input type="hidden" name="seedmore_settings[model]"                value="<?php echo esc_attr( $opts['model'] ); ?>">
            <input type="hidden" name="seedmore_settings[temperature]"          value="<?php echo esc_attr( $opts['temperature'] ); ?>">
            <input type="hidden" name="seedmore_settings[max_tokens]"           value="<?php echo esc_attr( $opts['max_tokens'] ); ?>">
            <input type="hidden" name="seedmore_settings[system_prompt]"        value="<?php echo esc_attr( $opts['system_prompt'] ); ?>">
            <input type="hidden" name="seedmore_settings[bot_name]"             value="<?php echo esc_attr( $opts['bot_name'] ); ?>">
            <input type="hidden" name="seedmore_settings[user_name]"            value="<?php echo esc_attr( $opts['user_name'] ); ?>">
            <input type="hidden" name="seedmore_settings[start_message]"        value="<?php echo esc_attr( $opts['start_message'] ); ?>">
            <input type="hidden" name="seedmore_settings[placeholder]"          value="<?php echo esc_attr( $opts['placeholder'] ); ?>">
            <input type="hidden" name="seedmore_settings[send_label]"           value="<?php echo esc_attr( $opts['send_label'] ); ?>">
            <input type="hidden" name="seedmore_settings[bubble_text]"          value="<?php echo esc_attr( $opts['bubble_text'] ); ?>">
            <input type="hidden" name="seedmore_settings[max_input_length]"     value="<?php echo esc_attr( $opts['max_input_length'] ); ?>">
            <input type="hidden" name="seedmore_settings[max_history]"          value="<?php echo esc_attr( $opts['max_history'] ); ?>">
            <input type="hidden" name="seedmore_settings[window_mode]"          value="<?php echo esc_attr( $opts['window_mode'] ); ?>">
            <input type="hidden" name="seedmore_settings[position]"             value="<?php echo esc_attr( $opts['position'] ); ?>">
            <input type="hidden" name="seedmore_settings[accent_color]"         value="<?php echo esc_attr( $opts['accent_color'] ); ?>">
            <input type="hidden" name="seedmore_settings[show_icon_bubble]"     value="<?php echo $opts['show_icon_bubble'] ? '1' : ''; ?>">
            <input type="hidden" name="seedmore_settings[theme]"                value="<?php echo esc_attr( $opts['theme'] ); ?>">
            <input type="hidden" name="seedmore_settings[ai_avatar_icon]"       value="<?php echo esc_attr( $opts['ai_avatar_icon'] ); ?>">
            <input type="hidden" name="seedmore_settings[guest_avatar_icon]"    value="<?php echo esc_attr( $opts['guest_avatar_icon'] ); ?>">
            <input type="hidden" name="seedmore_settings[show_ai_avatar]"       value="<?php echo $opts['show_ai_avatar'] ? '1' : ''; ?>">
            <input type="hidden" name="seedmore_settings[show_user_avatar]"     value="<?php echo $opts['show_user_avatar'] ? '1' : ''; ?>">
            <input type="hidden" name="seedmore_settings[show_guest_avatar]"    value="<?php echo $opts['show_guest_avatar'] ? '1' : ''; ?>">
            <input type="hidden" name="seedmore_settings[streaming]"            value="<?php echo $opts['streaming'] ? '1' : ''; ?>">
            <input type="hidden" name="seedmore_settings[save_conversations]"   value="<?php echo $opts['save_conversations'] ? '1' : ''; ?>">
            <input type="hidden" name="seedmore_settings[enable_markdown]"      value="<?php echo $opts['enable_markdown'] ? '1' : ''; ?>">
            <input type="hidden" name="seedmore_settings[enable_code_highlight]" value="<?php echo $opts['enable_code_highlight'] ? '1' : ''; ?>">

            <input type="hidden" name="seedmore_settings[rate_limit]"           value="<?php echo esc_attr( $opts['rate_limit'] ); ?>">
            <input type="hidden" name="seedmore_settings[show_compliance]"      value="<?php echo $opts['show_compliance'] ? '1' : ''; ?>">
            <input type="hidden" name="seedmore_settings[compliance_text]"      value="<?php echo esc_attr( $opts['compliance_text'] ); ?>">

            <!-- AI Connection -->
            <div class="seedmore-section">
                <h2>AI Connection</h2>
                <p class="description" style="margin-bottom:1em;">Model behaviour, appearance, and conversation settings are configured in the <a href="<?php echo esc_url( admin_url( 'admin.php?page=seedmore&tab=chatbot' ) ); ?>">Chatbot</a> tab.</p>
                <table class="form-table">
                    <tr>
                        <th>Provider</th>
                        <td>
                            <select name="seedmore_settings[provider]" id="seedmore-provider">
                                <option value="openai_assistants" <?php selected( $opts['provider'], 'openai_assistants' ); ?>>OpenAI Assistants API (Recommended)</option>
                                <option value="openai"            <?php selected( $opts['provider'], 'openai' ); ?>>OpenAI Chat Completions</option>
                                <option value="anthropic"         <?php selected( $opts['provider'], 'anthropic' ); ?>>Anthropic (Claude)</option>
                                <option value="custom"            <?php selected( $opts['provider'], 'custom' ); ?>>Custom (OpenAI-compatible)</option>
                            </select>
                            <p class="description">OpenAI Assistants enables file search for the Georgia Appleseed knowledge base.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>API Key</th>
                        <td>
                            <input type="text" name="seedmore_settings[api_key]"
                                   value="<?php echo esc_attr( $masked_key ); ?>"
                                   class="regular-text" placeholder="sk-...">
                        </td>
                    </tr>
                    <input type="hidden" name="seedmore_settings[openai_assistant_id]" value="<?php echo esc_attr( $opts['openai_assistant_id'] ); ?>">
                    <tr class="seedmore-row-custom">
                        <th>Custom API URL</th>
                        <td>
                            <input type="url" name="seedmore_settings[api_url]"
                                   value="<?php echo esc_url( $opts['api_url'] ); ?>"
                                   class="regular-text" placeholder="https://your-api.com/v1/chat/completions">
                            <p class="description">Only used when Provider is "Custom".</p>
                        </td>
                    </tr>
                </table>
            </div>

            <h3>Referrals</h3>
            <table class="form-table">
                <tr>
                    <th>Notification Email</th>
                    <td>
                        <input type="email" name="seedmore_settings[referral_notify_email]"
                               value="<?php echo esc_attr( $opts['referral_notify_email'] ); ?>"
                               class="regular-text"
                               placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
                        <p class="description">Where to send new referral alerts. Defaults to the WordPress admin email.</p>
                    </td>
                </tr>
                <tr>
                    <th>Email Subject Prefix</th>
                    <td>
                        <input type="text" name="seedmore_settings[referral_email_subject]"
                               value="<?php echo esc_attr( $opts['referral_email_subject'] ); ?>"
                               class="regular-text"
                               placeholder="[Seedmore Referral]">
                        <p class="description">Prepended to referral notification email subjects.</p>
                    </td>
                </tr>
            </table>

            <?php submit_button( 'Save Settings' ); ?>
        </form>

        <script>
        (function() {
            var provider = document.getElementById('seedmore-provider');
            if (!provider) return;
            function toggleRows() {
                var val = provider.value;
                document.querySelectorAll('.seedmore-row-custom').forEach(function(r) {
                    r.style.display = val === 'custom' ? '' : 'none';
                });
            }
            provider.addEventListener('change', toggleRows);
            toggleRows();
        })();
        </script>
        <?php
    }

    // ── Tab: Referrals ─────────────────────────────────────────

    public function ajax_update_referral() {
        check_ajax_referer( 'seedmore_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );

        $id    = (int) ( $_POST['id'] ?? 0 );
        $field = sanitize_key( $_POST['field'] ?? '' );
        $value = sanitize_textarea_field( wp_unslash( $_POST['value'] ?? '' ) );

        if ( $id < 1 || $field !== 'status' ) {
            wp_send_json_error( 'Invalid request' );
        }

        $allowed_statuses = [ 'new', 'contacted', 'no_response', 'resolved' ];
        if ( ! in_array( $value, $allowed_statuses, true ) ) {
            wp_send_json_error( 'Invalid status' );
        }

        Seedmore_DB::update_referral( $id, [ 'status' => $value ] );
        wp_send_json_success();
    }

    public function ajax_delete_referral() {
        check_ajax_referer( 'seedmore_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );

        $id = (int) ( $_POST['id'] ?? 0 );
        if ( $id < 1 ) {
            wp_send_json_error( 'Invalid ID' );
        }

        Seedmore_DB::delete_referral( $id );
        wp_send_json_success();
    }

    public function ajax_add_referral_note() {
        check_ajax_referer( 'seedmore_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );

        $referral_id = (int) ( $_POST['referral_id'] ?? 0 );
        $note        = sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) );

        if ( $referral_id < 1 || $note === '' ) {
            wp_send_json_error( 'Invalid request' );
        }

        $user   = wp_get_current_user();
        $author = $user->display_name ?: $user->user_login;

        $row = Seedmore_DB::insert_referral_note( $referral_id, $note, $author );
        wp_send_json_success( $row );
    }

    public function ajax_add_conversation_note() {
        check_ajax_referer( 'seedmore_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );

        $conversation_id = (int) ( $_POST['conversation_id'] ?? 0 );
        $note            = sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) );

        if ( $conversation_id < 1 || $note === '' ) {
            wp_send_json_error( 'Invalid request' );
        }

        $user   = wp_get_current_user();
        $author = $user->display_name ?: $user->user_login;

        $row = Seedmore_DB::insert_conversation_note( $conversation_id, $note, $author );
        wp_send_json_success( $row );
    }

    public function ajax_update_conversation_labels() {
        check_ajax_referer( 'seedmore_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );

        $conversation_id = (int) ( $_POST['conversation_id'] ?? 0 );
        $labels          = isset( $_POST['labels'] ) ? (array) $_POST['labels'] : [];

        if ( $conversation_id < 1 ) {
            wp_send_json_error( 'Invalid request' );
        }

        Seedmore_DB::save_conversation_labels( $conversation_id, $labels );
        wp_send_json_success();
    }

    private function render_tab_referrals() {
        $per_page = 20;
        $page     = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
        $offset   = ( $page - 1 ) * $per_page;
        $total    = Seedmore_DB::count_referrals();
        $referrals = Seedmore_DB::get_referrals( $per_page, $offset );
        $pages    = (int) ceil( $total / $per_page );

        $status_labels = [
            'new'         => 'New',
            'contacted'   => 'Contacted',
            'no_response' => 'No Response',
            'resolved'    => 'Resolved',
        ];

        $referral_ids = array_column( $referrals, 'id' );
        $notes_map    = Seedmore_DB::get_notes_for_referrals( array_map( 'intval', $referral_ids ) );
        ?>
        <h2>Referrals <span class="seedmore-count-badge"><?php echo esc_html( $total ); ?></span></h2>
        <p class="description">Families who submitted a contact request through the chatbot.</p>

        <?php if ( empty( $referrals ) ) : ?>
            <p>No referrals yet. They will appear here once families submit the contact form in the chatbot.</p>
        <?php else : ?>
        <table class="wp-list-table widefat striped seedmore-referrals-table">
            <thead>
                <tr>
                    <th style="white-space:nowrap">Reference ID</th>
                    <th>Name</th>
                    <th>Email</th>
                    <th style="white-space:nowrap">Phone</th>
                    <th style="white-space:nowrap">Best Time</th>
                    <th>Situation</th>
                    <th style="white-space:nowrap">Submitted</th>
                    <th style="white-space:nowrap">Status</th>
                    <th style="width:200px">Notes</th>
                    <th style="width:60px"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $referrals as $r ) :
                    $status_class  = 'seedmore-status--' . esc_attr( $r['status'] );
                    $referral_notes = $notes_map[ (int) $r['id'] ] ?? [];
                    $legacy_note    = trim( $r['admin_notes'] ?? '' );
                ?>
                <tr data-referral-id="<?php echo esc_attr( $r['id'] ); ?>">
                    <td style="white-space:nowrap"><code><?php echo esc_html( $r['reference_id'] ); ?></code></td>
                    <td><?php echo esc_html( $r['name'] ); ?></td>
                    <td style="word-break:break-all"><a href="mailto:<?php echo esc_attr( $r['email'] ); ?>"><?php echo esc_html( $r['email'] ); ?></a></td>
                    <td style="white-space:nowrap"><?php echo esc_html( $r['phone'] ?: '—' ); ?></td>
                    <td style="white-space:nowrap"><?php echo esc_html( ucfirst( $r['best_time'] ?: '—' ) ); ?></td>
                    <td class="seedmore-situation-cell"><?php echo esc_html( $r['situation'] ?: '—' ); ?></td>
                    <td style="white-space:nowrap"><?php echo esc_html( $r['submitted_at'] ); ?></td>
                    <td>
                        <select class="seedmore-status-select <?php echo esc_attr( $status_class ); ?>"
                                data-id="<?php echo esc_attr( $r['id'] ); ?>">
                            <?php foreach ( $status_labels as $val => $label ) : ?>
                                <option value="<?php echo esc_attr( $val ); ?>"
                                    <?php selected( $r['status'], $val ); ?>>
                                    <?php echo esc_html( $label ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td class="seedmore-notes-cell">
                        <div class="seedmore-note-log" data-id="<?php echo esc_attr( $r['id'] ); ?>">
                            <?php if ( $legacy_note ) : ?>
                            <div class="seedmore-note-entry seedmore-note-legacy">
                                <span class="seedmore-note-meta">legacy note</span>
                                <span class="seedmore-note-text"><?php echo esc_html( $legacy_note ); ?></span>
                            </div>
                            <?php endif; ?>
                            <?php foreach ( $referral_notes as $n ) : ?>
                            <div class="seedmore-note-entry">
                                <span class="seedmore-note-meta"><?php echo esc_html( date_i18n( 'M j', strtotime( $n['created_at'] ) ) . ' · ' . $n['author'] ); ?></span>
                                <span class="seedmore-note-text"><?php echo esc_html( $n['note'] ); ?></span>
                            </div>
                            <?php endforeach; ?>
                            <div class="seedmore-note-add-row">
                                <input type="text" class="seedmore-note-input" placeholder="Add a note…" maxlength="1000">
                                <button type="button" class="seedmore-note-btn button button-small">Add</button>
                            </div>
                        </div>
                    </td>
                    <td>
                        <button type="button"
                                class="seedmore-delete-referral button button-small"
                                data-id="<?php echo esc_attr( $r['id'] ); ?>"
                                data-ref="<?php echo esc_attr( $r['reference_id'] ); ?>">
                            Delete
                        </button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ( $pages > 1 ) : ?>
        <div class="tablenav bottom">
            <div class="tablenav-pages">
                <?php
                echo paginate_links( [
                    'base'      => add_query_arg( 'paged', '%#%' ),
                    'format'    => '',
                    'current'   => $page,
                    'total'     => $pages,
                ] );
                ?>
            </div>
        </div>
        <?php endif; ?>

        <script>
        (function() {
            var nonce   = seedmoreAdminNonce;
            var ajaxUrl = seedmoreAjaxUrl;

            document.querySelectorAll('.seedmore-status-select').forEach(function(sel) {
                sel.addEventListener('change', function() {
                    var id  = sel.dataset.id;
                    var val = sel.value;
                    sel.className = sel.className.replace(/seedmore-status--\S+/g, '').trim();
                    sel.classList.add('seedmore-status--' + val);
                    var fd = new FormData();
                    fd.append('action', 'seedmore_update_referral');
                    fd.append('nonce',  nonce);
                    fd.append('id',     id);
                    fd.append('field',  'status');
                    fd.append('value',  val);
                    fetch(ajaxUrl, { method: 'POST', body: fd });
                });
            });

            document.querySelectorAll('.seedmore-note-log').forEach(function(log) {
                var btn   = log.querySelector('.seedmore-note-btn');
                var input = log.querySelector('.seedmore-note-input');
                var id    = log.dataset.id;

                function addNote() {
                    var text = input.value.trim();
                    if (!text) return;
                    btn.disabled = true;
                    var fd = new FormData();
                    fd.append('action',      'seedmore_add_referral_note');
                    fd.append('nonce',       nonce);
                    fd.append('referral_id', id);
                    fd.append('note',        text);
                    fetch(ajaxUrl, { method: 'POST', body: fd })
                        .then(function(r) { return r.json(); })
                        .then(function(data) {
                            if (!data.success) return;
                            var n    = data.data;
                            var date = new Date(n.created_at.replace(' ', 'T'));
                            var mon  = date.toLocaleString('en-US', {month:'short'});
                            var day  = date.getDate();
                            var meta = mon + ' ' + day + ' · ' + n.author;
                            var entry = document.createElement('div');
                            entry.className = 'seedmore-note-entry';
                            entry.innerHTML =
                                '<span class="seedmore-note-meta">' + seedmoreEscHtml(meta) + '</span>' +
                                '<span class="seedmore-note-text">' + seedmoreEscHtml(n.note) + '</span>';
                            log.querySelector('.seedmore-note-add-row').insertAdjacentElement('beforebegin', entry);
                            input.value = '';
                        })
                        .finally(function() { btn.disabled = false; });
                }

                btn.addEventListener('click', addNote);
                input.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter') { e.preventDefault(); addNote(); }
                });
            });

            document.querySelectorAll('.seedmore-delete-referral').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var id  = btn.dataset.id;
                    var ref = btn.dataset.ref;
                    if (!confirm('Delete referral ' + ref + '? This cannot be undone.')) return;
                    btn.disabled = true;
                    var fd = new FormData();
                    fd.append('action', 'seedmore_delete_referral');
                    fd.append('nonce',  nonce);
                    fd.append('id',     id);
                    fetch(ajaxUrl, { method: 'POST', body: fd })
                        .then(function(r) { return r.json(); })
                        .then(function(data) {
                            if (data.success) {
                                var row = btn.closest('tr');
                                if (row) row.remove();
                            } else {
                                btn.disabled = false;
                                alert('Delete failed.');
                            }
                        })
                        .catch(function() {
                            btn.disabled = false;
                            alert('Delete failed.');
                        });
                });
            });

            function seedmoreEscHtml(str) {
                return String(str)
                    .replace(/&/g,'&amp;').replace(/</g,'&lt;')
                    .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
            }
        })();
        </script>
        <?php endif; ?>
        <?php
    }
}
