<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * REST API endpoint for Seedmore.
 * POST /wp-json/seedmore/v1/chat
 */
class Seedmore_REST_API {

    private static $instance = null;
    private $settings;
    private $pending_usage = null;

    private static $model_rates = [
        'gpt-4o-mini'       => [ 'in' =>  0.15, 'out' =>  0.60 ],
        'gpt-4o'            => [ 'in' =>  5.00, 'out' => 15.00 ],
        'gpt-4-turbo'       => [ 'in' => 10.00, 'out' => 30.00 ],
        'gpt-4'             => [ 'in' => 30.00, 'out' => 60.00 ],
        'gpt-3.5-turbo'     => [ 'in' =>  0.50, 'out' =>  1.50 ],
        'claude-opus-4'     => [ 'in' => 15.00, 'out' => 75.00 ],
        'claude-sonnet-4'   => [ 'in' =>  3.00, 'out' => 15.00 ],
        'claude-haiku-4'    => [ 'in' =>  0.80, 'out' =>  4.00 ],
        'claude-3-5-sonnet' => [ 'in' =>  3.00, 'out' => 15.00 ],
        'claude-3-5-haiku'  => [ 'in' =>  0.80, 'out' =>  4.00 ],
        'claude-3-opus'     => [ 'in' => 15.00, 'out' => 75.00 ],
        'claude-3-sonnet'   => [ 'in' =>  3.00, 'out' => 15.00 ],
        'claude-3-haiku'    => [ 'in' =>  0.25, 'out' =>  1.25 ],
    ];

    private function calculate_cost( string $model, int $prompt, int $completion ): float {
        $model_lower = strtolower( $model );
        foreach ( self::$model_rates as $key => $rate ) {
            if ( strpos( $model_lower, $key ) !== false ) {
                return ( $prompt * $rate['in'] + $completion * $rate['out'] ) / 1_000_000;
            }
        }
        return ( $prompt + $completion ) * 0.000001;
    }

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->settings = Seedmore_Settings::instance();
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes() {
        register_rest_route( 'seedmore/v1', '/chat', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'handle_chat' ],
            'permission_callback' => [ $this, 'check_permissions' ],
        ] );
        register_rest_route( 'seedmore/v1', '/referral', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'handle_referral' ],
            'permission_callback' => [ $this, 'check_permissions' ],
        ] );
        register_rest_route( 'seedmore/v1', '/transcript', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'handle_transcript' ],
            'permission_callback' => [ $this, 'check_permissions' ],
        ] );
        register_rest_route( 'seedmore/v1', '/config', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'handle_config' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public function handle_config() {
        $s = $this->settings;
        return rest_ensure_response( [
            'botName'           => $s->get( 'bot_name' ),
            'startMessage'      => $s->get( 'start_message' ),
            'placeholder'       => $s->get( 'placeholder' ),
            'sendLabel'         => $s->get( 'send_label' ),
            'clearLabel'        => $s->get( 'clear_label' ),
            'maxInputLength'    => (int)  $s->get( 'max_input_length' ),
            'streaming'         => (bool) $s->get( 'streaming' ),
            'theme'             => $s->get( 'theme' ),
            'accentColor'       => $s->get( 'accent_color' ),
            'windowMode'        => $s->get( 'window_mode' ),
            'bubbleText'        => $s->get( 'bubble_text' ),
            'showBubble'        => (bool) $s->get( 'show_icon_bubble' ),
            'markdown'          => (bool) $s->get( 'enable_markdown' ),
            'codeHighlight'     => (bool) $s->get( 'enable_code_highlight' ),
            'saveConversations' => (bool) $s->get( 'save_conversations' ),
            'headerSubtitle'    => $s->get( 'header_subtitle' ),
            'aiAvatarIcon'      => $s->get( 'ai_avatar_icon' ),
            'complianceText'    => $s->get( 'compliance_text' ),
            'showCompliance'    => (bool) $s->get( 'show_compliance' ),
            'showCopyButton'    => (bool) $s->get( 'show_copy_button' ),
            'position'          => $s->get( 'position' ),
        ] );
    }

    // ── Permissions ────────────────────────────────────────────

    public function check_permissions( WP_REST_Request $request ): bool {
        $nonce = $request->get_header( 'X-WP-Nonce' );
        if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
            $nonce = $request->get_param( '_wpnonce' );
            if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
                return false;
            }
        }

        $allowed = $this->settings->get( 'allowed_roles' );
        if ( ! empty( $allowed ) ) {
            if ( ! is_user_logged_in() ) return false;
            $user  = wp_get_current_user();
            $match = array_intersect( $allowed, $user->roles );
            if ( empty( $match ) ) return false;
        }

        return true;
    }

    // ── Main Handler ───────────────────────────────────────────

    public function handle_chat( WP_REST_Request $request ) {
        $message    = sanitize_text_field( $request->get_param( 'message' ) ?? '' );
        $history    = $request->get_param( 'messages' ) ?? [];
        $stream     = (bool) ( $request->get_param( 'stream' ) ?? $this->settings->get( 'streaming' ) );
        $session_id = sanitize_text_field( $request->get_param( 'session_id' ) ?? '' );

        if ( empty( $message ) ) {
            return new WP_Error( 'empty_message', 'Message cannot be empty.', [ 'status' => 400 ] );
        }

        // Rate limiting
        $limit = (int) $this->settings->get( 'rate_limit' );
        if ( $limit > 0 ) {
            $ip   = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );
            $key  = 'seedmore_rate_' . md5( $ip );
            $hits = (int) get_transient( $key );
            if ( $hits >= $limit ) {
                return new WP_Error( 'rate_limited', 'Too many messages. Please try again later.', [ 'status' => 429 ] );
            }
            set_transient( $key, $hits + 1, HOUR_IN_SECONDS );
        }

        // Conversation tracking
        $conversation = null;
        if ( (bool) $this->settings->get( 'save_conversations' ) && ! empty( $session_id ) ) {
            $conversation = Seedmore_DB::get_or_create_conversation( $session_id );
        }

        $clean_history = $this->sanitize_history( $history );
        $provider      = $this->settings->get( 'provider' );

        if ( $stream ) {
            return $this->stream_response( $provider, $message, $clean_history, $conversation );
        }
        return $this->standard_response( $provider, $message, $clean_history, $conversation );
    }

    // ── Response Modes ─────────────────────────────────────────

    private function standard_response( string $provider, string $message, array $history, ?array $conversation ) {
        try {
            $this->pending_usage = null;
            $reply  = $this->call_provider( $provider, $message, $history, false, $conversation );
            $urgent = $this->detect_urgency( $reply );

            if ( $conversation ) {
                Seedmore_DB::save_message( (int) $conversation['id'], 'user',      $message );
                Seedmore_DB::save_message( (int) $conversation['id'], 'assistant', $reply );
                if ( $urgent ) {
                    Seedmore_DB::mark_urgent( (int) $conversation['id'] );
                }
            }

            if ( $this->pending_usage ) {
                $u = $this->pending_usage;
                Seedmore_DB::log_usage( $u['provider'], $u['model'], $u['prompt'], $u['completion'], $u['cost'] );
            }

            return rest_ensure_response( [
                'success' => true,
                'reply'   => $reply,
                'urgent'  => $urgent,
            ] );
        } catch ( Exception $e ) {
            return new WP_Error( 'api_error', $e->getMessage(), [ 'status' => 500 ] );
        }
    }

    private function stream_response( string $provider, string $message, array $history, ?array $conversation ) {
        header( 'Content-Type: text/event-stream' );
        header( 'Cache-Control: no-cache' );
        header( 'X-Accel-Buffering: no' );
        while ( ob_get_level() > 0 ) {
            ob_end_clean();
        }

        if ( $conversation ) {
            Seedmore_DB::save_message( (int) $conversation['id'], 'user', $message );
        }

        try {
            $this->pending_usage = null;
            $used_fallback = false;
            try {
                $full_reply = $this->call_provider( $provider, $message, $history, true, $conversation );
            } catch ( Exception $stream_err ) {
                // Streaming failed — fall back to non-streaming and send reply as tokens
                $this->pending_usage = null;
                $used_fallback       = true;
                $full_reply          = $this->call_provider( $provider, $message, $history, false, $conversation );
            }

            $urgent = $this->detect_urgency( $full_reply );

            if ( $conversation ) {
                Seedmore_DB::save_message( (int) $conversation['id'], 'assistant', $full_reply );
                if ( $urgent ) {
                    Seedmore_DB::mark_urgent( (int) $conversation['id'] );
                }
            }

            if ( $this->pending_usage ) {
                $u = $this->pending_usage;
                Seedmore_DB::log_usage( $u['provider'], $u['model'], $u['prompt'], $u['completion'], $u['cost'] );
            }

            if ( $used_fallback ) {
                foreach ( mb_str_split( $full_reply, 20 ) as $chunk ) {
                    $this->sse_send( 'token', [ 'text' => $chunk ] );
                }
            }

            $this->sse_send( 'done', [ 'success' => true, 'urgent' => $urgent ] );
        } catch ( Exception $e ) {
            $this->sse_send( 'error', [ 'message' => $e->getMessage() ] );
        }

        die();
    }

    // ── Provider Dispatch ──────────────────────────────────────

    private function call_provider( string $provider, string $message, array $history, bool $stream, ?array $conversation ): string {
        $api_key = $this->settings->get( 'api_key' );
        if ( empty( $api_key ) ) {
            $api_key = getenv( 'OPENAI_API_KEY' ) ?: ( defined( 'OPENAI_API_KEY' ) ? OPENAI_API_KEY : '' );
        }
        if ( empty( $api_key ) ) {
            throw new Exception( 'API key is not configured. Go to Seedmore → Settings.' );
        }

        // Auto-fallback: if assistants is selected but no assistant ID, use direct completions
        if ( 'openai_assistants' === $provider && empty( $this->settings->get( 'openai_assistant_id' ) ) ) {
            $provider = 'openai';
        }

        switch ( $provider ) {
            case 'openai_assistants':
                return $this->call_assistants( $api_key, $message, $stream, $conversation );

            case 'anthropic':
                $messages = $this->build_api_messages( $message, $history );
                return $this->call_anthropic( $api_key, $messages, $stream );

            case 'custom':
                $url      = $this->settings->get( 'api_url' );
                $messages = $this->build_api_messages( $message, $history );
                return $this->call_openai_compatible( $url, $api_key, $messages, $stream );

            case 'openai':
            default:
                $messages = $this->build_api_messages( $message, $history );
                return $this->call_openai_compatible( 'https://api.openai.com/v1/chat/completions', $api_key, $messages, $stream );
        }
    }

    // ── OpenAI Assistants API ──────────────────────────────────

    private function call_assistants( string $api_key, string $message, bool $stream, ?array $conversation ): string {
        $assistant_id = $this->settings->get( 'openai_assistant_id' );
        if ( empty( $assistant_id ) ) {
            throw new Exception( 'OpenAI Assistant ID is not configured. Go to Seedmore → Settings.' );
        }

        // Retrieve or create thread
        $thread_id = $conversation['thread_id'] ?? '';
        if ( empty( $thread_id ) ) {
            $thread_id = $this->assistants_create_thread( $api_key );
            if ( $conversation ) {
                Seedmore_DB::update_thread_id( (int) $conversation['id'], $thread_id );
            }
        }

        // Add the user's message to the thread
        $this->assistants_add_message( $api_key, $thread_id, $message );

        if ( $stream ) {
            return $this->assistants_stream_run( $api_key, $thread_id, $assistant_id );
        }
        return $this->assistants_run_and_wait( $api_key, $thread_id, $assistant_id );
    }

    private function assistants_create_thread( string $api_key ): string {
        $response = $this->http_post( 'https://api.openai.com/v1/threads', [
            'timeout' => 30,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
                'OpenAI-Beta'   => 'assistants=v2',
            ],
            'body' => '{}',
        ] );

        if ( is_wp_error( $response ) ) {
            throw new Exception( 'Could not create thread: ' . $response->get_error_message() );
        }

        $data = json_decode( ( is_wp_error( $response ) ? '' : ( $response['body'] ?? '' ) ), true );
        if ( empty( $data['id'] ) ) {
            throw new Exception( 'Invalid thread response from OpenAI.' );
        }
        return $data['id'];
    }

    private function assistants_add_message( string $api_key, string $thread_id, string $content ) {
        $response = $this->http_post( "https://api.openai.com/v1/threads/{$thread_id}/messages", [
            'timeout' => 30,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
                'OpenAI-Beta'   => 'assistants=v2',
            ],
            'body' => wp_json_encode( [ 'role' => 'user', 'content' => $content ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            throw new Exception( 'Could not add message to thread: ' . $response->get_error_message() );
        }
    }

    private function assistants_run_and_wait( string $api_key, string $thread_id, string $assistant_id ): string {
        $response = $this->http_post( "https://api.openai.com/v1/threads/{$thread_id}/runs", [
            'timeout' => 120,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
                'OpenAI-Beta'   => 'assistants=v2',
            ],
            'body' => wp_json_encode( [ 'assistant_id' => $assistant_id ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            throw new Exception( 'Could not create run: ' . $response->get_error_message() );
        }

        $run    = json_decode( ( is_wp_error( $response ) ? '' : ( $response['body'] ?? '' ) ), true );
        $run_id = $run['id'] ?? '';
        if ( empty( $run_id ) ) {
            throw new Exception( 'Invalid run response from OpenAI.' );
        }

        // Poll until completed (max 2 minutes)
        for ( $i = 0; $i < 60; $i++ ) {
            sleep( 2 );
            $status_response = $this->http_get( "https://api.openai.com/v1/threads/{$thread_id}/runs/{$run_id}", [
                'timeout' => 30,
                'headers' => [
                    'Authorization' => 'Bearer ' . $api_key,
                    'OpenAI-Beta'   => 'assistants=v2',
                ],
            ] );

            if ( is_wp_error( $status_response ) ) continue;

            $run_data = json_decode( ( is_wp_error( $status_response ) ? '' : ( $status_response['body'] ?? '' ) ), true );
            $status   = $run_data['status'] ?? '';

            if ( 'completed' === $status ) {
                if ( isset( $run_data['usage'] ) ) {
                    $p = (int) ( $run_data['usage']['prompt_tokens'] ?? 0 );
                    $c = (int) ( $run_data['usage']['completion_tokens'] ?? 0 );
                    $this->pending_usage = [
                        'provider'   => 'openai_assistants',
                        'model'      => $run_data['model'] ?? 'assistant',
                        'prompt'     => $p,
                        'completion' => $c,
                        'cost'       => $this->calculate_cost( $run_data['model'] ?? '', $p, $c ),
                    ];
                }
                break;
            }
            if ( in_array( $status, [ 'failed', 'cancelled', 'expired' ], true ) ) {
                throw new Exception( "Run ended with status: {$status}." );
            }
        }

        // Retrieve the latest assistant message
        $msgs_response = $this->http_get( "https://api.openai.com/v1/threads/{$thread_id}/messages?limit=1&order=desc", [
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Bearer ' . $api_key,
                'OpenAI-Beta'   => 'assistants=v2',
            ],
        ] );

        if ( is_wp_error( $msgs_response ) ) {
            throw new Exception( 'Could not retrieve messages: ' . $msgs_response->get_error_message() );
        }

        $msgs_data = json_decode( ( is_wp_error( $msgs_response ) ? '' : ( $msgs_response['body'] ?? '' ) ), true );
        $text      = '';
        foreach ( ( $msgs_data['data'][0]['content'] ?? [] ) as $block ) {
            if ( ( $block['type'] ?? '' ) === 'text' ) {
                $text .= $block['text']['value'] ?? '';
            }
        }
        return $text;
    }

    private function assistants_stream_run( string $api_key, string $thread_id, string $assistant_id ): string {
        $url       = "https://api.openai.com/v1/threads/{$thread_id}/runs";
        $body      = wp_json_encode( [ 'assistant_id' => $assistant_id, 'stream' => true ] );
        $full_text = '';
        $cur_event = '';
        $run_usage = null;

        $tls_ver = CURL_SSLVERSION_TLSv1_2;
        if ( defined( 'CURL_SSLVERSION_MAX_TLSv1_2' ) ) {
            $tls_ver |= CURL_SSLVERSION_MAX_TLSv1_2;
        }

        $ch = curl_init( $url );
        curl_setopt_array( $ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $api_key,
                'OpenAI-Beta: assistants=v2',
            ],
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_SSLVERSION     => $tls_ver,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_WRITEFUNCTION  => function( $ch, $chunk ) use ( &$full_text, &$cur_event, &$run_usage ) {
                foreach ( explode( "\n", $chunk ) as $line ) {
                    $line = rtrim( $line );
                    if ( strpos( $line, 'event: ' ) === 0 ) {
                        $cur_event = trim( substr( $line, 7 ) );
                        continue;
                    }
                    if ( strpos( $line, 'data: ' ) === 0 ) {
                        $raw = substr( $line, 6 );
                        if ( '[DONE]' === $raw ) continue;

                        $json = json_decode( $raw, true );
                        if ( ! $json ) continue;

                        if ( 'thread.run.completed' === $cur_event && isset( $json['usage'] ) ) {
                            $run_usage = $json;
                        }

                        if ( 'thread.message.delta' === $cur_event ) {
                            foreach ( ( $json['delta']['content'] ?? [] ) as $block ) {
                                if ( ( $block['type'] ?? '' ) === 'text' ) {
                                    $t = $block['text']['value'] ?? '';
                                    if ( '' !== $t ) {
                                        $full_text .= $t;
                                        $this->sse_send( 'token', [ 'text' => $t ] );
                                    }
                                }
                            }
                        }
                    }
                }
                return strlen( $chunk );
            },
        ] );

        curl_exec( $ch );
        $err = curl_error( $ch );
        curl_close( $ch );

        if ( $err ) {
            throw new Exception( 'Streaming error: ' . $err );
        }

        if ( $run_usage && isset( $run_usage['usage'] ) ) {
            $p = (int) ( $run_usage['usage']['prompt_tokens'] ?? 0 );
            $c = (int) ( $run_usage['usage']['completion_tokens'] ?? 0 );
            $this->pending_usage = [
                'provider'   => 'openai_assistants',
                'model'      => $run_usage['model'] ?? 'assistant',
                'prompt'     => $p,
                'completion' => $c,
                'cost'       => $this->calculate_cost( $run_usage['model'] ?? '', $p, $c ),
            ];
        }

        return $full_text;
    }

    // ── HTTP helpers (PHP streams — forces TLS 1.2 to bypass OpenSSL 3.x bug) ─

    private function socket_request( string $method, string $url, array $headers = [], string $body = '', int $timeout = 120 ): string {
        $p      = parse_url( $url );
        $host   = $p['host'];
        $port   = $p['port'] ?? ( $p['scheme'] === 'https' ? 443 : 80 );
        $path   = ( $p['path'] ?? '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
        $is_tls = ( $p['scheme'] === 'https' );

        // SSL context used when stream_socket_enable_crypto is called
        $ctx = stream_context_create( [
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true,
                'SNI_enabled'       => true,
                'peer_name'         => $host,
            ],
        ] );

        // Open a plain TCP socket first — avoids OpenSSL 3.x ssl:// EOF bug
        $socket = stream_socket_client( "tcp://{$host}:{$port}", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx );
        if ( ! $socket ) {
            throw new Exception( "TCP connection to {$host} failed: {$errstr} ({$errno})" );
        }
        stream_set_timeout( $socket, $timeout );

        if ( $is_tls ) {
            // Negotiate TLS 1.2 explicitly — STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT pins the
            // version so the OpenSSL 3.x "unexpected eof" bug (which hits TLS 1.3) is avoided.
            $ok = stream_socket_enable_crypto( $socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT );
            if ( ! $ok ) {
                $last = error_get_last();
                fclose( $socket );
                throw new Exception( 'TLS 1.2 handshake failed to ' . $host . ': ' . ( $last['message'] ?? 'unknown' ) );
            }
        }

        // HTTP/1.0 avoids chunked transfer-encoding entirely
        $req  = "{$method} {$path} HTTP/1.0\r\n";
        $req .= "Host: {$host}\r\n";
        $req .= "Accept-Encoding: identity\r\n";
        foreach ( $headers as $k => $v ) {
            $req .= "{$k}: {$v}\r\n";
        }
        if ( $body !== '' ) {
            $req .= 'Content-Length: ' . strlen( $body ) . "\r\n";
        }
        $req .= "\r\n" . $body;

        fwrite( $socket, $req );

        $response = '';
        while ( ! feof( $socket ) ) {
            $chunk = fread( $socket, 8192 );
            if ( $chunk === false ) break;
            $response .= $chunk;
        }
        fclose( $socket );

        $split = strpos( $response, "\r\n\r\n" );
        if ( $split === false ) {
            throw new Exception( 'Invalid HTTP response (no header delimiter). Got: ' . substr( $response, 0, 200 ) );
        }

        return substr( $response, $split + 4 );
    }

    private function http_post( string $url, array $args ): array|\WP_Error {
        $headers = $args['headers'] ?? [];
        $body    = $args['body']    ?? '';
        $timeout = $args['timeout'] ?? 120;
        try {
            $raw  = $this->socket_request( 'POST', $url, $headers, $body, (int) $timeout );
            $data = json_decode( $raw, true );
            // Wrap in WP_Error-compatible shape so call sites work unchanged
            return [ 'body' => $raw, 'response' => [ 'code' => 200 ] ];
        } catch ( Exception $e ) {
            return new \WP_Error( 'socket_error', $e->getMessage() );
        }
    }

    private function http_get( string $url, array $args ): array|\WP_Error {
        $headers = $args['headers'] ?? [];
        $timeout = $args['timeout'] ?? 30;
        try {
            $raw = $this->socket_request( 'GET', $url, $headers, '', (int) $timeout );
            return [ 'body' => $raw, 'response' => [ 'code' => 200 ] ];
        } catch ( Exception $e ) {
            return new \WP_Error( 'socket_error', $e->getMessage() );
        }
    }

    // ── OpenAI Chat Completions ────────────────────────────────

    private function get_knowledge_context(): string {
        $docs = Seedmore_DB::get_active_knowledge();
        if ( empty( $docs ) ) return '';

        $parts       = [];
        $total_chars = 0;
        $max_chars   = 12000;

        foreach ( $docs as $doc ) {
            $content = trim( $doc['content'] );
            if ( empty( $content ) ) continue;

            if ( $total_chars + strlen( $content ) > $max_chars ) {
                $content = substr( $content, 0, $max_chars - $total_chars );
            }

            $parts[]      = '[Document: ' . $doc['title'] . "]\n" . $content;
            $total_chars += strlen( $content );

            if ( $total_chars >= $max_chars ) break;
        }

        if ( empty( $parts ) ) return '';

        return "\n\n---\nKNOWLEDGE BASE\nUse the following documents to inform your responses:\n\n"
            . implode( "\n\n", $parts )
            . "\n---";
    }

    private function call_openai_compatible( string $url, string $api_key, array $messages, bool $stream ): string {
        $system  = $this->settings->get( 'system_prompt' ) . $this->get_knowledge_context();
        $model   = $this->settings->get( 'model' );
        $temp    = (float) $this->settings->get( 'temperature' );
        $max_tok = (int) $this->settings->get( 'max_tokens' );

        $body = [
            'model'       => $model,
            'messages'    => array_merge( [ [ 'role' => 'system', 'content' => $system ] ], $messages ),
            'temperature' => $temp,
            'max_tokens'  => $max_tok,
            'stream'      => $stream,
        ];

        if ( $stream ) {
            return $this->stream_curl( $url, $api_key, $body, 'openai' );
        }

        $response = $this->http_post( $url, [
            'timeout' => 120,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ],
            'body' => wp_json_encode( $body ),
        ] );

        if ( is_wp_error( $response ) ) {
            throw new Exception( 'API request failed: ' . $response->get_error_message() );
        }
        $data = json_decode( ( is_wp_error( $response ) ? '' : ( $response['body'] ?? '' ) ), true );
        if ( isset( $data['error'] ) ) {
            throw new Exception( $data['error']['message'] ?? 'Unknown API error.' );
        }

        if ( isset( $data['usage'] ) ) {
            $p = (int) ( $data['usage']['prompt_tokens'] ?? 0 );
            $c = (int) ( $data['usage']['completion_tokens'] ?? 0 );
            $this->pending_usage = [
                'provider'   => $this->settings->get( 'provider' ),
                'model'      => $model,
                'prompt'     => $p,
                'completion' => $c,
                'cost'       => $this->calculate_cost( $model, $p, $c ),
            ];
        }

        return $data['choices'][0]['message']['content'] ?? '';
    }

    // ── Anthropic ──────────────────────────────────────────────

    private function call_anthropic( string $api_key, array $messages, bool $stream ): string {
        $system  = $this->settings->get( 'system_prompt' ) . $this->get_knowledge_context();
        $model   = $this->settings->get( 'model' );
        $temp    = (float) $this->settings->get( 'temperature' );
        $max_tok = (int) $this->settings->get( 'max_tokens' );

        $body = [
            'model'       => $model,
            'system'      => $system,
            'messages'    => $messages,
            'max_tokens'  => $max_tok,
            'temperature' => $temp,
            'stream'      => $stream,
        ];

        if ( $stream ) {
            return $this->stream_curl( 'https://api.anthropic.com/v1/messages', $api_key, $body, 'anthropic' );
        }

        $response = $this->http_post( 'https://api.anthropic.com/v1/messages', [
            'timeout' => 120,
            'headers' => [
                'Content-Type'      => 'application/json',
                'x-api-key'         => $api_key,
                'anthropic-version' => '2023-06-01',
            ],
            'body' => wp_json_encode( $body ),
        ] );

        if ( is_wp_error( $response ) ) {
            throw new Exception( 'API request failed: ' . $response->get_error_message() );
        }
        $data = json_decode( ( is_wp_error( $response ) ? '' : ( $response['body'] ?? '' ) ), true );
        if ( isset( $data['error'] ) ) {
            throw new Exception( $data['error']['message'] ?? 'Unknown API error.' );
        }

        if ( isset( $data['usage'] ) ) {
            $p = (int) ( $data['usage']['input_tokens'] ?? 0 );
            $c = (int) ( $data['usage']['output_tokens'] ?? 0 );
            $this->pending_usage = [
                'provider'   => 'anthropic',
                'model'      => $model,
                'prompt'     => $p,
                'completion' => $c,
                'cost'       => $this->calculate_cost( $model, $p, $c ),
            ];
        }

        $text = '';
        foreach ( ( $data['content'] ?? [] ) as $block ) {
            if ( 'text' === $block['type'] ) $text .= $block['text'];
        }
        return $text;
    }

    // ── cURL Streaming (Chat Completions / Anthropic) ──────────

    private function stream_curl( string $url, string $api_key, array $body, string $format ): string {
        $full_text  = '';
        $input_tok  = 0;
        $output_tok = 0;
        $line_buf   = '';   // buffers incomplete SSE lines split across CURL chunks
        $ch         = curl_init( $url );
        $headers    = [ 'Content-Type: application/json' ];

        if ( 'anthropic' === $format ) {
            $headers[] = 'x-api-key: ' . $api_key;
            $headers[] = 'anthropic-version: 2023-06-01';
        } else {
            $headers[] = 'Authorization: Bearer ' . $api_key;
            $body['stream_options'] = [ 'include_usage' => true ];
        }

        // Pin TLS to 1.2 max — CURL_SSLVERSION_TLSv1_2 alone sets the minimum;
        // OR-ing CURL_SSLVERSION_MAX_TLSv1_2 also caps the maximum, bypassing the
        // OpenSSL 3.x "unexpected eof" bug that fires during TLS 1.3 handshakes on Docker Desktop.
        $tls_version = CURL_SSLVERSION_TLSv1_2;
        if ( defined( 'CURL_SSLVERSION_MAX_TLSv1_2' ) ) {
            $tls_version |= CURL_SSLVERSION_MAX_TLSv1_2;
        }

        curl_setopt_array( $ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => wp_json_encode( $body ),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_SSLVERSION     => $tls_version,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_WRITEFUNCTION  => function( $ch, $chunk ) use ( $format, &$full_text, &$input_tok, &$output_tok, &$line_buf ) {
                $line_buf .= $chunk;
                $lines     = explode( "\n", $line_buf );
                $line_buf  = array_pop( $lines ); // last element may be an incomplete line — save for next chunk
                foreach ( $lines as $line ) {
                    $line = trim( $line );
                    if ( '' === $line || 'data: [DONE]' === $line ) continue;
                    if ( strpos( $line, 'data: ' ) !== 0 ) continue;
                    $json = json_decode( substr( $line, 6 ), true );
                    if ( ! $json ) continue;

                    if ( 'anthropic' === $format ) {
                        $type = $json['type'] ?? '';
                        if ( 'message_start' === $type ) {
                            $input_tok = (int) ( $json['message']['usage']['input_tokens'] ?? 0 );
                        } elseif ( 'message_delta' === $type ) {
                            $output_tok = (int) ( $json['usage']['output_tokens'] ?? 0 );
                        }
                    } elseif ( isset( $json['usage'] ) && empty( $json['choices'] ) ) {
                        $input_tok  = (int) ( $json['usage']['prompt_tokens'] ?? 0 );
                        $output_tok = (int) ( $json['usage']['completion_tokens'] ?? 0 );
                    }

                    $t = $this->extract_stream_text( $json, $format );
                    if ( '' !== $t ) {
                        $full_text .= $t;
                        $this->sse_send( 'token', [ 'text' => $t ] );
                    }
                }
                return strlen( $chunk );
            },
        ] );

        curl_exec( $ch );
        $err = curl_error( $ch );
        curl_close( $ch );

        if ( $err ) {
            throw new Exception( 'Streaming error: ' . $err );
        }

        if ( $input_tok > 0 || $output_tok > 0 ) {
            $model = $this->settings->get( 'model' );
            $this->pending_usage = [
                'provider'   => $this->settings->get( 'provider' ),
                'model'      => $model,
                'prompt'     => $input_tok,
                'completion' => $output_tok,
                'cost'       => $this->calculate_cost( $model, $input_tok, $output_tok ),
            ];
        }

        return $full_text;
    }

    private function extract_stream_text( array $data, string $format ): string {
        if ( 'anthropic' === $format ) {
            return ( ( $data['type'] ?? '' ) === 'content_block_delta' )
                ? ( $data['delta']['text'] ?? '' )
                : '';
        }
        return $data['choices'][0]['delta']['content'] ?? '';
    }

    // ── Referral Handler ───────────────────────────────────────

    public function handle_referral( WP_REST_Request $request ) {
        $name       = sanitize_text_field( $request->get_param( 'name' ) ?? '' );
        $email      = sanitize_email( $request->get_param( 'email' ) ?? '' );
        $phone      = sanitize_text_field( $request->get_param( 'phone' ) ?? '' );
        $best_time  = sanitize_key( $request->get_param( 'best_time' ) ?? '' );
        $situation  = sanitize_textarea_field( $request->get_param( 'situation' ) ?? '' );
        $session_id = sanitize_text_field( $request->get_param( 'session_id' ) ?? '' );

        if ( empty( $name ) ) {
            return new WP_Error( 'missing_name', 'Full name is required.', [ 'status' => 400 ] );
        }
        if ( empty( $email ) || ! is_email( $email ) ) {
            return new WP_Error( 'invalid_email', 'A valid email address is required.', [ 'status' => 400 ] );
        }

        $reference_id = Seedmore_DB::insert_referral( [
            'session_id' => $session_id,
            'name'       => $name,
            'email'      => $email,
            'phone'      => $phone,
            'best_time'  => $best_time,
            'situation'  => $situation,
        ] );

        $subject_prefix = $this->settings->get( 'referral_email_subject' ) ?: '[Seedmore Referral]';
        $notify_email   = $this->settings->get( 'referral_notify_email' ) ?: get_option( 'admin_email' );

        // Pull conversation history for context
        $chat_messages = ! empty( $session_id ) ? Seedmore_DB::get_messages_by_session( $session_id ) : [];

        // Notify staff
        $staff_body  = "New referral received via Seedmore chatbot.\n\n";
        $staff_body .= "---- REFERRAL DETAILS ----\n";
        $staff_body .= "Reference ID : {$reference_id}\n";
        $staff_body .= "Session ID   : " . ( $session_id ?: '(not recorded)' ) . "\n";
        $staff_body .= "Name         : {$name}\n";
        $staff_body .= "Email        : {$email}\n";
        $staff_body .= "Phone        : " . ( $phone ?: '(not provided)' ) . "\n";
        $staff_body .= "Best time    : " . ( $best_time ?: '(not specified)' ) . "\n";
        $staff_body .= "\nSituation described by user:\n{$situation}\n";

        if ( ! empty( $chat_messages ) ) {
            $staff_body .= "\n---- CHAT CONVERSATION SUMMARY ----\n";
            $staff_body .= "(Last " . count( $chat_messages ) . " message(s) from this session)\n\n";
            foreach ( $chat_messages as $msg ) {
                $who      = 'assistant' === $msg['role'] ? 'Seedmore' : 'User';
                $content  = wp_strip_all_tags( (string) $msg['content'] );
                // Truncate very long messages so the email stays readable
                if ( mb_strlen( $content ) > 500 ) {
                    $content = mb_substr( $content, 0, 497 ) . '...';
                }
                $staff_body .= "[{$who}]\n{$content}\n\n";
            }
        }

        $staff_body .= "---- ACTIONS ----\n";
        $staff_body .= 'View referrals: ' . admin_url( 'admin.php?page=seedmore&tab=referrals' );
        wp_mail( $notify_email, "{$subject_prefix} New Request — {$reference_id}", $staff_body );

        // Confirm to user
        $user_body  = "Thank you for reaching out to Georgia Appleseed, {$name}!\n\n";
        $user_body .= "We received your request and will follow up at {$email}";
        $user_body .= $phone ? " or {$phone}" : '';
        $user_body .= ".\n\nYour reference ID is: {$reference_id}\n\n";
        $user_body .= "If you have urgent questions, call us at (678) 336-7242.\n\n";
        $user_body .= "— Georgia Appleseed";
        wp_mail( $email, "{$subject_prefix} We Received Your Request — {$reference_id}", $user_body );

        return rest_ensure_response( [
            'success'      => true,
            'reference_id' => $reference_id,
        ] );
    }

    // ── Transcript Handler ─────────────────────────────────────

    public function handle_transcript( WP_REST_Request $request ) {
        $email      = sanitize_email( $request->get_param( 'email' ) ?? '' );
        $session_id = sanitize_text_field( $request->get_param( 'session_id' ) ?? '' );

        if ( empty( $email ) || ! is_email( $email ) ) {
            return new WP_Error( 'invalid_email', 'A valid email address is required.', [ 'status' => 400 ] );
        }
        if ( empty( $session_id ) ) {
            return new WP_Error( 'missing_session', 'Session ID is required.', [ 'status' => 400 ] );
        }

        $messages = Seedmore_DB::get_messages_by_session( $session_id );
        if ( empty( $messages ) ) {
            return new WP_Error( 'no_messages', 'No conversation found for this session.', [ 'status' => 404 ] );
        }

        $lines   = [ 'Seedmore Chat — Georgia Appleseed', 'Date: ' . current_time( 'F j, Y g:i a' ), '', '' ];
        foreach ( $messages as $msg ) {
            $who     = 'assistant' === $msg['role'] ? 'Seedmore' : 'You';
            $lines[] = $who . ': ' . wp_strip_all_tags( $msg['content'] );
            $lines[] = '';
        }
        $body = implode( "\n", $lines );

        $sent = wp_mail( $email, 'Your Seedmore Chat Transcript — Georgia Appleseed', $body );

        if ( ! $sent ) {
            return new WP_Error( 'mail_failed', 'Could not send the transcript. Please try again.', [ 'status' => 500 ] );
        }

        return rest_ensure_response( [ 'success' => true ] );
    }

    // ── Urgency Detection ──────────────────────────────────────

    private function detect_urgency( string $text ): bool {
        $keywords = [
            'hearing tomorrow', 'hearing today', 'hearing tonight', 'hearing in the morning',
            'within 24 hours', 'emergency', 'expelled today', 'suspended today',
            'meeting tomorrow', 'tribunal tomorrow', 'tribunal today',
        ];
        $lower = strtolower( $text );
        foreach ( $keywords as $kw ) {
            if ( str_contains( $lower, $kw ) ) return true;
        }
        return false;
    }

    // ── Helpers ────────────────────────────────────────────────

    private function build_api_messages( string $new_message, array $history ): array {
        $max = (int) $this->settings->get( 'max_history' );
        if ( $max > 0 && count( $history ) > $max ) {
            $history = array_slice( $history, -$max );
        }
        $history[] = [ 'role' => 'user', 'content' => $new_message ];
        return $history;
    }

    private function sanitize_history( array $history ): array {
        $clean = [];
        foreach ( $history as $msg ) {
            if ( ! is_array( $msg ) ) continue;
            $role    = $msg['role'] ?? '';
            $content = $msg['content'] ?? '';
            if ( in_array( $role, [ 'user', 'assistant' ], true ) && ! empty( $content ) ) {
                $clean[] = [
                    'role'    => $role,
                    'content' => sanitize_textarea_field( $content ),
                ];
            }
        }
        return $clean;
    }

    private function sse_send( string $event, array $data ) {
        echo "event: {$event}\n";
        echo 'data: ' . wp_json_encode( $data ) . "\n\n";
        if ( ob_get_level() > 0 ) ob_end_flush();
        flush();
    }
}
