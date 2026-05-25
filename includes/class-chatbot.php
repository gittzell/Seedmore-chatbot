<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class Seedmore_Chatbot {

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
        add_shortcode( 'seedmore', [ $this, 'render_shortcode' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'wp_footer', [ $this, 'inject_popup' ] );
        add_action( 'template_redirect', [ $this, 'render_preview_page' ] );
    }

    public function render_preview_page() {
        if ( ! isset( $_GET['seedmore_preview'] ) || ! current_user_can( 'manage_options' ) ) return;

        $css_url = SEEDMORE_URL . 'assets/css/chatbot.css?v=' . SEEDMORE_VERSION;
        $js_url  = SEEDMORE_URL . 'assets/js/chatbot.js?v=' . SEEDMORE_VERSION;
        $config  = wp_json_encode( array_merge( $this->get_front_config(), [
            'nonce' => wp_create_nonce( 'wp_rest' ),
        ] ) );
        $pos     = esc_attr( $this->settings->get( 'position' ) );

        echo '<!DOCTYPE html><html><head>';
        echo '<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<link rel="stylesheet" href="' . esc_url( $css_url ) . '">';
        echo '<style>html,body{margin:0;padding:0;background:#f0f4f8;min-height:100vh;}</style>';
        echo '</head><body>';
        echo '<div id="seedmore-popup" class="seedmore-chatbot seedmore-popup seedmore-pos-' . $pos . '" data-mode="popup"></div>';
        echo '<script>var seedmore_config=' . $config . ';</script>';
        echo '<script src="' . esc_url( $js_url ) . '"></script>';
        echo '<script>(function(){var t=setInterval(function(){var el=document.querySelector(".seedmore-chatbot");if(el&&el.__seedmore){clearInterval(t);if(!el.__seedmore.isOpen)el.__seedmore.toggle();}},50);})();</script>';
        echo '</body></html>';
        exit;
    }

    public function enqueue_assets() {
        wp_enqueue_style(
            'seedmore-chatbot',
            SEEDMORE_URL . 'assets/css/chatbot.css',
            [],
            SEEDMORE_VERSION
        );
        wp_enqueue_script(
            'seedmore-chatbot',
            SEEDMORE_URL . 'assets/js/chatbot.js',
            [],
            SEEDMORE_VERSION,
            true
        );
        wp_localize_script( 'seedmore-chatbot', 'seedmore_config', $this->get_front_config() );
    }

    private function get_front_config(): array {
        return [
            'restUrl'           => esc_url_raw( rest_url( 'seedmore/v1/chat' ) ),
            'configUrl'         => esc_url_raw( rest_url( 'seedmore/v1/config' ) ),
            'referralUrl'       => esc_url_raw( rest_url( 'seedmore/v1/referral' ) ),
            'transcriptUrl'     => esc_url_raw( rest_url( 'seedmore/v1/transcript' ) ),
            'nonce'             => wp_create_nonce( 'wp_rest' ),
            'botName'           => $this->settings->get( 'bot_name' ),
            'userName'          => $this->settings->get( 'user_name' ),
            'startMessage'      => $this->settings->get( 'start_message' ),
            'placeholder'       => $this->settings->get( 'placeholder' ),
            'sendLabel'         => $this->settings->get( 'send_label' ),
            'clearLabel'        => $this->settings->get( 'clear_label' ),
            'maxInputLength'    => (int) $this->settings->get( 'max_input_length' ),
            'streaming'         => (bool) $this->settings->get( 'streaming' ),
            'position'          => $this->settings->get( 'position' ),
            'theme'             => $this->settings->get( 'theme' ),
            'accentColor'       => $this->settings->get( 'accent_color' ),
            'windowMode'        => $this->settings->get( 'window_mode' ),
            'bubbleText'        => $this->settings->get( 'bubble_text' ),
            'showBubble'        => (bool) $this->settings->get( 'show_icon_bubble' ),
            'markdown'          => (bool) $this->settings->get( 'enable_markdown' ),
            'codeHighlight'     => (bool) $this->settings->get( 'enable_code_highlight' ),
            'saveConversations' => (bool) $this->settings->get( 'save_conversations' ),
            'headerSubtitle'    => $this->settings->get( 'header_subtitle' ),
            'aiAvatarIcon'      => $this->settings->get( 'ai_avatar_icon' ),
            'complianceText'    => $this->settings->get( 'compliance_text' ),
            'showCompliance'    => (bool) $this->settings->get( 'show_compliance' ),
            'showCopyButton'    => (bool) $this->settings->get( 'show_copy_button' ),
        ];
    }

    public function render_shortcode( $atts ): string {
        // Inject the popup into wp_footer so it appears fixed in the corner,
        // just like "Add to all pages" mode — not inline where the tag sits.
        add_action( 'wp_footer', [ $this, 'inject_shortcode_popup' ] );
        return '';
    }

    public function inject_shortcode_popup(): void {
        // inject_popup() already handles this when window_mode === 'popup'.
        if ( $this->settings->get( 'window_mode' ) === 'popup' ) return;
        $pos = $this->settings->get( 'position' );
        echo '<div id="seedmore-popup" class="seedmore-chatbot seedmore-popup seedmore-pos-' . esc_attr( $pos ) . '" data-mode="popup"></div>';
    }

    public function inject_popup() {
        if ( $this->settings->get( 'window_mode' ) !== 'popup' ) return;

        $pos = $this->settings->get( 'position' );
        echo '<div id="seedmore-popup" class="seedmore-chatbot seedmore-popup seedmore-pos-' . esc_attr( $pos ) . '" data-mode="popup"></div>';
    }
}
