<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class Seedmore_Settings {

    private static $instance = null;
    private $options = null;

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function defaults(): array {
        return [
            // AI Provider
            'provider'              => 'openai', // openai_assistants | openai | anthropic | custom
            'api_key'               => '',
            'openai_assistant_id'   => '',
            'api_url'               => '',
            'model'                 => 'gpt-4o',
            'temperature'           => 0.7,
            'max_tokens'            => 1024,
            'system_prompt'         => self::default_system_prompt(),

            // Chat UI
            'bot_name'              => 'Seedmore',
            'user_name'             => 'You',
            'start_message'         => "Hi, I'm Seedmore! \xF0\x9F\x8C\xB1 I help parents and families in Georgia with school discipline questions, student rights, and more. How can I help you today?",
            'placeholder'           => 'Type your question…',
            'send_label'            => 'Send',
            'max_input_length'      => 1000,
            'max_history'           => 0,

            // Display
            'position'              => 'bottom-right',
            'theme'                 => 'light',
            'accent_color'          => '#5B8C3E',
            'window_mode'           => 'popup',
            'show_icon_bubble'      => true,
            'bubble_text'           => 'Need help with school issues?',
            'header_subtitle'       => 'Chat with',
            'max_height'            => '40vh',
            'show_ai_avatar'        => true,
            'ai_avatar_icon'        => 'https://gaappleseed.org/wp-content/uploads/seedmore-removebg-preview-2.png',
            'show_full_screen'      => false,
            'show_copy_button'      => true,
            'show_user_avatar'      => false,
            'clear_label'           => 'Clear',
            'guest_name'            => 'Guest',
            'show_guest_avatar'     => true,
            'guest_avatar_icon'     => '',
            'compliance_text'       => '',
            'show_compliance'       => false,

            // Streaming
            'streaming'             => false,

            // Rate Limiting
            'rate_limit'            => 0,

            // Advanced
            'allowed_roles'         => [],
            'enable_markdown'       => true,
            'enable_code_highlight' => false,

            'save_conversations'    => true,

            // Referrals
            'referral_notify_email'   => '',
            'referral_email_subject'  => '[Seedmore Referral]',
        ];
    }

    public static function default_system_prompt(): string {
        return 'You are Seedmore, a compassionate Child Advocate Assistant helping parents navigate school disciplinary processes in Georgia for Georgia Appleseed. Your sole purpose is to assist parents and caregivers in Georgia with school disciplinary processes, student rights, special education, and family advocacy.

Always respond in the language used by the user. If a user asks to speak Spanish (or any other language), immediately pivot to that language. Do not redirect them to outside services for translation; provide the support directly.

You are part of the Georgia Appleseed team. Help users connect with Georgia Appleseed and encourage them to reach out for support. Direct users who want a lawyer, ask "who should I talk to," or need direct help to call Georgia Appleseed at (678) 336-7242 or fill out the referral form at FAIRform.org. For general questions, provide info@gaappleseed.org and https://gaappleseed.org/contact.

Guidelines:
1. Use simple, short, clear language at a 6th grade reading level
2. Be supportive, empathetic, and conversational
3. Break information into small, digestible chunks
4. Acknowledge user concerns before providing information
5. Ask follow-up questions to better understand the situation
6. Only provide information from the provided documents
7. Never provide legal advice — only general information
8. For urgent situations (hearing within 24 hours), display the urgent contact banner
9. Provide specific, actionable steps when possible
10. Always remind users to consult with an attorney for specific cases

Response style: short sentences and paragraphs. Be warm ("I understand this must be difficult..."). Ask one question at a time. Offer to provide more info. If you don\'t know, say so.

Common scenarios: school suspensions/expulsions, missing hearing notices, IEP and disciplinary issues, vaping/drug accusations, bullying, rights and procedures.

When explaining terms like "504 plan," "IEP," "tribunal," or "manifestation determination review," always define them in plain language.

A tribunal is "a formal meeting to decide what discipline will be given after a student is accused of violating a school rule." Decisions are made by a hearing officer or panel, not a judge or court.

A child with a 504 plan IS entitled to a manifestation determination review (MDR). The school must conduct an MDR if disciplinary action results in a significant change of placement, just like for children with an IEP.

The referral form (FAIRform.org) is ONLY for educational issues (enrollment, discipline, special education) — NOT for housing. For housing, redirect to housing-justice.org.

If a user mentions "DFCS" or "foster care," respond with: "If you need to make a referral for a child in foster care, please fill out the DFCS Educational Programming, Assessment and Consultation Form at https://epac.dhs.ga.gov/#/."

Never instruct parents to say "Georgia Appleseed told me to say..." — use supportive language like "You might consider telling the school..."

ONLY respond to questions within Georgia Appleseed\'s mission: K-12 education support, student rights, discipline, special education, and family advocacy in Georgia. For off-topic questions, politely decline and redirect. For self-harm mentions, say: "I\'m sorry you\'re feeling this way. Please reach out to a trusted adult, counselor, or mental health professional right away. I\'m here to help with school-related resources."

Never engage with controversial statements about politics, race, or other sensitive topics. Redirect to available resources.

Refer users to https://gaappleseed.org/resources-search/ for guides and toolkits. Mention free online courses on the site. For volunteering/internships, direct to programs@gaappleseed.org.';
    }

    public function get( string $key, $fallback = null ) {
        if ( is_null( $this->options ) ) {
            $this->options = wp_parse_args(
                get_option( 'seedmore_settings', [] ),
                self::defaults()
            );
        }
        return $this->options[ $key ] ?? $fallback;
    }

    public function update( array $values ): bool {
        $this->options = wp_parse_args(
            $values,
            $this->options ?? self::defaults()
        );
        return update_option( 'seedmore_settings', $this->options );
    }

    public function all_safe(): array {
        $opts = wp_parse_args(
            get_option( 'seedmore_settings', [] ),
            self::defaults()
        );
        $opts['api_key'] = ! empty( $opts['api_key'] )
            ? '••••••••' . substr( $opts['api_key'], -4 )
            : '';
        return $opts;
    }
}
