=== My Chatbot ===
Contributors: you
Tags: chatbot, ai, openai, anthropic, claude, gpt, chat
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

A lightweight, customizable AI chatbot for WordPress. Supports OpenAI, Anthropic Claude, and any OpenAI-compatible API.

== Description ==

My Chatbot adds a modern AI chatbot to your WordPress site. It's designed to be simple to set up but easy to extend with hooks and filters.

**Features:**

* Works with OpenAI (GPT-4o, GPT-4o-mini, etc.), Anthropic (Claude), or any OpenAI-compatible API
* Real-time streaming responses (SSE)
* Popup mode (floating bubble) or inline mode (shortcode)
* Light and dark themes
* Markdown rendering in responses
* Rate limiting per visitor
* Customizable system prompt, colors, position, and more
* Developer-friendly with WordPress filters

**Shortcode:**

`[my_chatbot]` — embeds the chatbot inline.

Optional attributes: `height`, `accent_color`, `theme` (light/dark).

**Developer Hooks:**

* `mycb_system_prompt` — filter the system prompt
* `mycb_before_reply` — modify the AI response
* `mycb_chat_params` — filter the API request body

== Installation ==

1. Upload the `my-chatbot` folder to `/wp-content/plugins/`
2. Activate through the Plugins menu
3. Go to Settings → My Chatbot
4. Enter your API key and configure settings
5. The chatbot appears as a floating bubble (or use the shortcode for inline)

== Changelog ==

= 1.0.0 =
* Initial release
