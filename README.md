# Seedmore Chatbot

A lightweight, customizable AI chatbot plugin for WordPress. Supports OpenAI, Anthropic Claude, and any OpenAI-compatible API.

- **Requires at least:** WordPress 5.8
- **Tested up to:** WordPress 6.7
- **Requires PHP:** 7.4
- **Stable tag:** 1.0.0
- **License:** GPLv2 or later

## Description

Seedmore Chatbot adds a modern AI chatbot to your WordPress site. It's designed to be simple to set up but easy to extend with hooks and filters.

## Features

- Works with OpenAI (GPT-4o, GPT-4o-mini, etc.), Anthropic (Claude), or any OpenAI-compatible API
- Real-time streaming responses (SSE)
- Popup mode (floating bubble) or inline mode (shortcode)
- Light and dark themes
- Markdown rendering in responses
- Rate limiting per visitor
- Customizable system prompt, colors, position, and more
- Developer-friendly with WordPress filters

## Shortcode

```
[my_chatbot]
```

Embeds the chatbot inline. Optional attributes: `height`, `accent_color`, `theme` (light/dark).

## Developer Hooks

| Hook | Purpose |
|------|---------|
| `mycb_system_prompt` | Filter the system prompt |
| `mycb_before_reply` | Modify the AI response |
| `mycb_chat_params` | Filter the API request body |

## Installation

1. Upload the `seedmore` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **Settings → Seedmore Chatbot**.
4. Enter your API key and configure settings.
5. The chatbot appears as a floating bubble, or use the shortcode for inline embedding.

## Configuration

API keys are read from environment variables. For local development with Docker:

1. Copy your key into a `.env` file at the project root:
   ```
   OPENAI_API_KEY=your-api-key-here
   ```
2. `docker-compose.yml` reads `${OPENAI_API_KEY}` and passes it to the WordPress container.

The `.env` file is gitignored — never commit your key.

## Changelog

### 1.0.0
- Initial release
