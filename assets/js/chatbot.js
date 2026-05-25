/**
 * Seedmore by Georgia Appleseed — Front-end JavaScript
 * Vanilla JS, no dependencies.
 */
(function () {
    'use strict';

    const CFG = window.seedmore_config || {};

    // ── Session ID ──────────────────────────────────────────
    function getSessionId() {
        let id = sessionStorage.getItem('seedmore_session');
        if (!id) {
            id = 'sess_' + Math.random().toString(36).slice(2) + Date.now().toString(36);
            sessionStorage.setItem('seedmore_session', id);
        }
        return id;
    }

    // ── Markdown Parser ─────────────────────────────────────
    function inlinemd(text) {
        let s = escapeHtml(text);
        s = s.replace(/\*\*([^*]+)\*\*/g,       '<strong>$1</strong>');
        s = s.replace(/\*([^*\s][^*]*?)\*/g,     '<em>$1</em>');
        s = s.replace(/`([^`]+)`/g,              '<code>$1</code>');
        s = s.replace(/\[([^\]]+)\]\((https?:\/\/[^)]+)\)/g,
            '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
        return s;
    }

    function md(text) {
        if (!CFG.markdown) return escapeHtml(text);

        // Extract fenced code blocks so their content is never re-processed.
        const codeBlocks = [];
        text = text.replace(/```(\w*)\n?([\s\S]*?)```/g, (_, lang, code) => {
            const i = codeBlocks.length;
            codeBlocks.push(
                `<pre><code${lang ? ` class="language-${escapeHtml(lang)}"` : ''}>${escapeHtml(code.trim())}</code></pre>`
            );
            return '\x02' + i + '\x03';
        });

        // Normalize "1.Text" (no space) → "1. Text" so the list regex matches.
        text = text.replace(/^(\d+)\.(?=\S)/gm, '$1. ');

        // Split into paragraph-level blocks on blank lines.
        const blocks = text.split(/\n{2,}/);

        const rendered = blocks.map(block => {
            if (!block.trim()) return '';

            // Restore any code block placeholders inside this block.
            if (/\x02\d+\x03/.test(block)) {
                return block.replace(/\x02(\d+)\x03/g, (_, i) => codeBlocks[+i]);
            }

            const lines = block.split('\n');

            // Walk lines, grouping consecutive list items.
            let html      = '';
            let listType  = null;
            let listItems = [];
            let paraLines = [];

            const flushList = () => {
                if (!listItems.length) return;
                html += `<${listType}>${listItems.join('')}</${listType}>`;
                listItems = [];
                listType  = null;
            };
            const flushPara = () => {
                if (!paraLines.length) return;
                html += `<p>${paraLines.map(inlinemd).join('<br>')}</p>`;
                paraLines = [];
            };

            for (const line of lines) {
                const t = line.trim();
                if (!t) continue;

                const olM = /^(\d+)[.)]\s+(.+)/.exec(t);
                const ulM = /^[-*+]\s+(.+)/.exec(t);

                if (olM) {
                    flushPara();
                    if (listType === 'ul') flushList();
                    listType = 'ol';
                    listItems.push(`<li>${inlinemd(olM[2])}</li>`);
                } else if (ulM) {
                    flushPara();
                    if (listType === 'ol') flushList();
                    listType = 'ul';
                    listItems.push(`<li>${inlinemd(ulM[1])}</li>`);
                } else {
                    flushList();
                    paraLines.push(line);
                }
            }

            flushList();
            flushPara();
            return html;
        });

        let result = rendered.join('');
        // Restore remaining code block placeholders.
        result = result.replace(/\x02(\d+)\x03/g, (_, i) => codeBlocks[+i]);
        return result || escapeHtml(text);
    }

    function escapeHtml(str) {
        const d = document.createElement('div');
        d.textContent = str;
        return d.innerHTML;
    }

    // ── SVG Icons ───────────────────────────────────────────
    const ICON_CHAT     = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>`;
    const ICON_CLOSE    = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>`;
    const ICON_SEND     = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>`;
    const ICON_DOWNLOAD = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>`;
    const ICON_MIC      = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/></svg>`;

    // ── Chatbot Class ───────────────────────────────────────
    class Seedmore {
        constructor(container) {
            this.container = container;
            this.mode      = container.dataset.mode || 'popup';
            this.messages  = [];
            this.isOpen      = false;
            this.isLoading   = false;
            this.isRecording = false;
            this.sessionId   = getSessionId();
            this.urgentShown = false;

            if (CFG.accentColor) {
                container.style.setProperty('--seedmore-accent', CFG.accentColor);
            }
            if (CFG.theme) {
                container.classList.add('seedmore-theme-' + CFG.theme);
            }

            this.render();
            this.bindEvents();

            if (CFG.showCompliance && CFG.complianceText && !sessionStorage.getItem('seedmore_consent')) {
                this.showConsentCard();
            }

            if (CFG.startMessage) {
                this.addMessage('bot', CFG.startMessage);
            }
        }

        _buildAvatarHtml(icon) {
            if (!icon) return '<span class="seedmore-avatar-emoji">🌱</span>';
            if (icon.startsWith('http') || icon.startsWith('/')) {
                return `<img src="${escapeHtml(icon)}" class="seedmore-avatar-img" alt="">`;
            }
            return `<span class="seedmore-avatar-emoji">${escapeHtml(icon)}</span>`;
        }

        render() {
            const avatarHtml = this._buildAvatarHtml(CFG.aiAvatarIcon || '');
            const subtitle   = CFG.headerSubtitle ? `<span class="seedmore-header-subtitle">${escapeHtml(CFG.headerSubtitle)}</span>` : '';
            const privacy    = CFG.complianceText
                ? `<p class="seedmore-privacy">${escapeHtml(CFG.complianceText)}</p>`
                : `<p class="seedmore-privacy">This chat may be reviewed to improve our services.</p>`;

            let html = '';

            if (this.mode === 'popup') {
                html += `
                    <button class="seedmore-toggle" aria-label="Toggle chat">
                        <span class="seedmore-icon-chat">${ICON_CHAT}</span>
                        <span class="seedmore-icon-close">${ICON_CLOSE}</span>
                    </button>`;
                if (CFG.showBubble && CFG.bubbleText) {
                    html += `<div class="seedmore-bubble-text">${escapeHtml(CFG.bubbleText)}</div>`;
                }
            }

            html += `
                <div class="seedmore-window">
                    <div class="seedmore-header">
                        <div class="seedmore-header-avatar">${avatarHtml}</div>
                        <div class="seedmore-header-text">
                            ${subtitle}
                            <span class="seedmore-header-name">${escapeHtml(CFG.botName || 'Seedmore')}</span>
                        </div>
                        <button class="seedmore-transcript-btn" aria-label="Save chat" title="Save chat transcript">${ICON_DOWNLOAD}</button>
                        <button class="seedmore-close-btn" aria-label="Close chat">${ICON_CLOSE}</button>
                    </div>
                    <div class="seedmore-transcript-menu" style="display:none">
                        <button class="seedmore-transcript-download">Download .txt</button>
                        <button class="seedmore-transcript-email">Email to me</button>
                    </div>
                    <div class="seedmore-messages" role="log" aria-live="polite"></div>
                    <div class="seedmore-input-area">
                        <div class="seedmore-input-row">
                            <textarea class="seedmore-input"
                                placeholder="${escapeHtml(CFG.placeholder || 'Type your message…')}"
                                maxlength="${CFG.maxInputLength || 1000}"
                                rows="1"
                                aria-label="Message input"></textarea>
                            <button class="seedmore-mic" aria-label="Voice input" title="Click to speak" type="button">${ICON_MIC}</button>
                            <button class="seedmore-send" aria-label="${escapeHtml(CFG.sendLabel || 'Send')}">
                                ${ICON_SEND}
                            </button>
                        </div>
                        <div class="seedmore-footer-row">
                            <p class="seedmore-privacy">Powered by <a href="https://gaappleseed.org" target="_blank" rel="noopener noreferrer">Georgia Appleseed</a></p>
                            <button class="seedmore-contact-btn" type="button">Contact Georgia Appleseed</button>
                        </div>
                    </div>
                </div>`;

            this.container.innerHTML = html;

            this.msgArea        = this.container.querySelector('.seedmore-messages');
            this.input          = this.container.querySelector('.seedmore-input');
            this.sendBtn        = this.container.querySelector('.seedmore-send');
            this.toggleBtn      = this.container.querySelector('.seedmore-toggle');
            this.closeBtn       = this.container.querySelector('.seedmore-close-btn');
            this.window         = this.container.querySelector('.seedmore-window');
            this.contactBtn     = this.container.querySelector('.seedmore-contact-btn');
            this.transcriptBtn  = this.container.querySelector('.seedmore-transcript-btn');
            this.transcriptMenu = this.container.querySelector('.seedmore-transcript-menu');
            this.micBtn         = this.container.querySelector('.seedmore-mic');
        }

        bindEvents() {
            if (this.toggleBtn) {
                this.toggleBtn.addEventListener('click', () => this.toggle());
            }
            if (this.closeBtn) {
                this.closeBtn.addEventListener('click', () => {
                    if (this.mode === 'inline') {
                        this.container.style.display = 'none';
                    } else {
                        this.toggle();
                    }
                });
            }
            this.sendBtn.addEventListener('click', () => this.send());
            this.input.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    this.send();
                }
            });
            this.input.addEventListener('input', () => {
                this.input.style.height = 'auto';
                this.input.style.height = Math.min(this.input.scrollHeight, 100) + 'px';
            });

            if (this.contactBtn) {
                this.contactBtn.addEventListener('click', () => this.showReferralForm());
            }

            if (this.transcriptBtn) {
                this.transcriptBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    const hidden = this.transcriptMenu.style.display === 'none';
                    this.transcriptMenu.style.display = hidden ? 'flex' : 'none';
                });
            }

            if (this.transcriptMenu) {
                this.transcriptMenu.querySelector('.seedmore-transcript-download')
                    .addEventListener('click', () => {
                        this.transcriptMenu.style.display = 'none';
                        this.downloadTranscript();
                    });
                this.transcriptMenu.querySelector('.seedmore-transcript-email')
                    .addEventListener('click', () => {
                        this.transcriptMenu.style.display = 'none';
                        this.showEmailTranscriptPrompt();
                    });
            }

            document.addEventListener('click', () => {
                if (this.transcriptMenu) this.transcriptMenu.style.display = 'none';
            });

            if (this.mode === 'inline') this.isOpen = true;

            if (this.micBtn) {
                this._bindVoiceInput();
            }
        }

        _bindVoiceInput() {
            const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
            if (!SR) {
                this.micBtn.title    = 'Voice input is not supported in this browser.';
                this.micBtn.disabled = true;
                return;
            }

            let recognition  = null;
            const placeholder = CFG.placeholder || 'Type your message…';

            this.micBtn.addEventListener('click', () => {
                if (this.isRecording) {
                    recognition && recognition.stop();
                    return;
                }

                recognition               = new SR();
                recognition.lang          = 'en-US';
                recognition.interimResults = true;
                recognition.continuous    = false;

                const baseText = this.input.value;

                recognition.onstart = () => {
                    this.isRecording = true;
                    this.micBtn.classList.add('seedmore-mic--active');
                    this.micBtn.setAttribute('aria-label', 'Stop recording');
                    this.input.placeholder = 'Listening…';
                };

                recognition.onresult = (e) => {
                    const transcript = Array.from(e.results).map(r => r[0].transcript).join('');
                    const prefix     = baseText && !baseText.endsWith(' ') ? baseText + ' ' : baseText;
                    this.input.value = prefix + transcript;
                    this.input.style.height = 'auto';
                    this.input.style.height = Math.min(this.input.scrollHeight, 100) + 'px';
                };

                recognition.onend = () => {
                    this.isRecording = false;
                    this.micBtn.classList.remove('seedmore-mic--active');
                    this.micBtn.setAttribute('aria-label', 'Voice input');
                    this.input.placeholder = placeholder;
                    this.input.focus();
                };

                recognition.onerror = () => {
                    this.isRecording = false;
                    this.micBtn.classList.remove('seedmore-mic--active');
                    this.micBtn.setAttribute('aria-label', 'Voice input');
                    this.input.placeholder = placeholder;
                };

                recognition.start();
            });
        }

        toggle() {
            this.isOpen = !this.isOpen;
            this.container.classList.toggle('seedmore-open', this.isOpen);
            if (this.isOpen) {
                setTimeout(() => this.input.focus(), 300);
            }
        }

        // ── Consent Card ───────────────────────────────────────

        showConsentCard() {
            const card = document.createElement('div');
            card.className = 'seedmore-consent-card';
            card.innerHTML =
                `<p class="seedmore-consent-text">${escapeHtml(CFG.complianceText)}</p>` +
                `<button class="seedmore-consent-btn" type="button">I UNDERSTAND</button>`;
            this.window.appendChild(card);
            const header = this.window.querySelector('.seedmore-header');
            if (header) card.style.top = header.offsetHeight + 'px';

            this.input.disabled = true;
            this.sendBtn.disabled = true;
            this.input.placeholder = 'Please accept the terms above to continue…';

            card.querySelector('.seedmore-consent-btn').addEventListener('click', () => {
                sessionStorage.setItem('seedmore_consent', '1');
                card.classList.add('seedmore-consent-card--out');
                setTimeout(() => {
                    card.remove();
                    this.input.disabled = false;
                    this.sendBtn.disabled = false;
                    this.input.placeholder = CFG.placeholder || 'Type your message…';
                    this.input.focus();
                }, 220);
            });
        }

        // ── Urgent Banner ──────────────────────────────────────

        showUrgentBanner() {
            if (this.urgentShown) return;
            this.urgentShown = true;

            const banner = document.createElement('div');
            banner.className = 'seedmore-urgent-banner';
            banner.innerHTML = `
                ⚠️ <strong>This sounds urgent!</strong> Please contact Georgia Appleseed right away:<br>
                📞 <a href="tel:6783367242">(678) 336-7242</a> &nbsp;|&nbsp;
                📧 <a href="mailto:info@gaappleseed.org">info@gaappleseed.org</a>`;

            // Insert after header, before messages
            const header = this.window.querySelector('.seedmore-header');
            if (header && header.nextSibling) {
                this.window.insertBefore(banner, header.nextSibling);
            }
        }

        // ── Messaging ──────────────────────────────────────────

        addMessage(role, content) {
            const cssClass = role === 'user' ? 'seedmore-msg-user' : 'seedmore-msg-bot';
            const div = document.createElement('div');
            div.className = `seedmore-msg ${cssClass}`;
            div.innerHTML = md(content);
            this.msgArea.appendChild(div);
            this.scrollToBottom();
            this.messages.push({ role: role === 'bot' ? 'assistant' : 'user', content });
            return div;
        }

        showTyping() {
            const div = document.createElement('div');
            div.className = 'seedmore-typing';
            div.innerHTML = '<span></span><span></span><span></span>';
            this.msgArea.appendChild(div);
            this.scrollToBottom();
            return div;
        }

        scrollToBottom() {
            requestAnimationFrame(() => {
                this.msgArea.scrollTop = this.msgArea.scrollHeight;
            });
        }

        // ── Referral Form ──────────────────────────────────────

        showReferralForm() {
            if (this.container.querySelector('.seedmore-referral-form')) return;

            const form = document.createElement('div');
            form.className = 'seedmore-referral-form';
            form.innerHTML = `
                <div class="seedmore-referral-header">Contact Georgia Appleseed</div>
                <p class="seedmore-referral-intro">Fill out the form and our team will follow up with you.</p>
                <div class="seedmore-rf-grid">
                    <div class="seedmore-rf-field">
                        <label class="seedmore-rf-label" for="rf-name">Full Name <span class="seedmore-required">*</span></label>
                        <input id="rf-name" type="text" class="seedmore-rf-name" autocomplete="name" placeholder="Your full name">
                    </div>
                    <div class="seedmore-rf-field">
                        <label class="seedmore-rf-label" for="rf-email">Email <span class="seedmore-required">*</span></label>
                        <input id="rf-email" type="email" class="seedmore-rf-email" autocomplete="email" placeholder="you@example.com">
                    </div>
                    <div class="seedmore-rf-half-row">
                        <div class="seedmore-rf-field">
                            <label class="seedmore-rf-label" for="rf-phone">Phone</label>
                            <input id="rf-phone" type="tel" class="seedmore-rf-phone" autocomplete="tel" placeholder="(555) 000-0000">
                        </div>
                        <div class="seedmore-rf-field">
                            <label class="seedmore-rf-label" for="rf-time">Best time</label>
                            <select id="rf-time" class="seedmore-rf-time">
                                <option value="">— Select —</option>
                                <option value="morning">Morning</option>
                                <option value="afternoon">Afternoon</option>
                                <option value="evening">Evening</option>
                            </select>
                        </div>
                    </div>
                    <div class="seedmore-rf-field">
                        <label class="seedmore-rf-label" for="rf-situation">Situation</label>
                        <textarea id="rf-situation" class="seedmore-rf-situation" rows="2" placeholder="Briefly describe what's happening…"></textarea>
                    </div>
                </div>
                <div class="seedmore-rf-error" style="display:none"></div>
                <div class="seedmore-rf-actions">
                    <button class="seedmore-rf-submit" type="button">Send Request</button>
                    <button class="seedmore-rf-cancel" type="button">Cancel</button>
                </div>
            `;

            this.msgArea.appendChild(form);
            this.scrollToBottom();
            form.querySelector('.seedmore-rf-name').focus();

            form.querySelector('.seedmore-rf-cancel').addEventListener('click', () => form.remove());
            form.querySelector('.seedmore-rf-submit').addEventListener('click', () => this.submitReferral(form));
        }

        async submitReferral(form) {
            const name      = form.querySelector('.seedmore-rf-name').value.trim();
            const email     = form.querySelector('.seedmore-rf-email').value.trim();
            const phone     = form.querySelector('.seedmore-rf-phone').value.trim();
            const best_time = form.querySelector('.seedmore-rf-time').value;
            const situation = form.querySelector('.seedmore-rf-situation').value.trim();
            const errorEl   = form.querySelector('.seedmore-rf-error');
            const submitBtn = form.querySelector('.seedmore-rf-submit');

            errorEl.style.display = 'none';

            if (!name) { errorEl.textContent = 'Please enter your full name.'; errorEl.style.display = 'block'; return; }
            if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                errorEl.textContent = 'Please enter a valid email address.'; errorEl.style.display = 'block'; return;
            }

            submitBtn.disabled = true;
            submitBtn.textContent = 'Sending…';

            try {
                const res = await fetch(CFG.referralUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': CFG.nonce },
                    body: JSON.stringify({ name, email, phone, best_time, situation, session_id: this.sessionId }),
                });
                const data = await res.json();

                if (data.success) {
                    form.remove();
                    const card = document.createElement('div');
                    card.className = 'seedmore-msg seedmore-msg-bot seedmore-referral-success';
                    card.innerHTML =
                        '<strong>Thank you, ' + escapeHtml(name) + '!</strong><br>' +
                        'We received your request and will follow up at ' + escapeHtml(email) + '.<br><br>' +
                        'Your reference ID: <code>' + escapeHtml(data.reference_id) + '</code><br><br>' +
                        'For urgent matters, call <a href="tel:6783367242">(678) 336-7242</a>.';
                    this.msgArea.appendChild(card);
                    this.scrollToBottom();
                } else {
                    errorEl.textContent = data.message || 'Something went wrong. Please try again.';
                    errorEl.style.display = 'block';
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Send Request';
                }
            } catch (err) {
                errorEl.textContent = 'Network error. Please try again.';
                errorEl.style.display = 'block';
                submitBtn.disabled = false;
                submitBtn.textContent = 'Send Request';
            }
        }

        // ── Transcript ─────────────────────────────────────────

        downloadTranscript() {
            if (this.messages.length === 0) {
                this.addMessage('bot', 'No conversation to download yet.');
                return;
            }
            const lines = [
                'Seedmore Chat — Georgia Appleseed',
                'Date: ' + new Date().toLocaleString(),
                '',
                '',
            ];
            this.messages.forEach(m => {
                lines.push((m.role === 'assistant' ? 'Seedmore' : 'You') + ': ' + m.content);
                lines.push('');
            });
            const blob = new Blob([lines.join('\n')], { type: 'text/plain' });
            const url  = URL.createObjectURL(blob);
            const a    = document.createElement('a');
            a.href     = url;
            a.download = 'seedmore-chat-' + new Date().toISOString().slice(0, 10) + '.txt';
            a.click();
            URL.revokeObjectURL(url);
        }

        showEmailTranscriptPrompt() {
            if (this.container.querySelector('.seedmore-email-prompt')) return;

            const prompt = document.createElement('div');
            prompt.className = 'seedmore-email-prompt';
            prompt.innerHTML = `
                <label>Email this conversation to:
                    <input type="email" class="seedmore-email-prompt-input" autocomplete="email" placeholder="you@example.com">
                </label>
                <div class="seedmore-email-prompt-error" style="display:none"></div>
                <div class="seedmore-rf-actions">
                    <button class="seedmore-email-prompt-send" type="button">Send Transcript</button>
                    <button class="seedmore-email-prompt-cancel" type="button">Cancel</button>
                </div>
            `;

            this.msgArea.appendChild(prompt);
            this.scrollToBottom();
            prompt.querySelector('.seedmore-email-prompt-input').focus();

            prompt.querySelector('.seedmore-email-prompt-cancel').addEventListener('click', () => prompt.remove());
            prompt.querySelector('.seedmore-email-prompt-send').addEventListener('click', async () => {
                const email   = prompt.querySelector('.seedmore-email-prompt-input').value.trim();
                const errorEl = prompt.querySelector('.seedmore-email-prompt-error');
                const sendBtn = prompt.querySelector('.seedmore-email-prompt-send');

                errorEl.style.display = 'none';
                if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                    errorEl.textContent = 'Please enter a valid email address.';
                    errorEl.style.display = 'block';
                    return;
                }

                sendBtn.disabled = true;
                sendBtn.textContent = 'Sending…';

                try {
                    const res = await fetch(CFG.transcriptUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': CFG.nonce },
                        body: JSON.stringify({ email, session_id: this.sessionId }),
                    });
                    const data = await res.json();

                    prompt.remove();
                    if (data.success) {
                        this.addMessage('bot', 'Transcript sent to ' + email + '. Check your inbox!');
                    } else {
                        this.addMessage('bot', '⚠️ ' + (data.message || 'Could not send the transcript. Please try again.'));
                    }
                } catch (err) {
                    prompt.remove();
                    this.addMessage('bot', '⚠️ Network error. Please try again.');
                }
            });
        }

        async send() {
            const text = this.input.value.trim();
            if (!text || this.isLoading) return;

            this.input.value = '';
            this.input.style.height = 'auto';
            this.addMessage('user', text);

            this.isLoading = true;
            this.sendBtn.disabled = true;

            const apiHistory = this.messages
                .slice(0, -1)
                .filter(m => m.role === 'user' || m.role === 'assistant');

            if (CFG.streaming) {
                await this.sendStreaming(text, apiHistory);
            } else {
                await this.sendStandard(text, apiHistory);
            }

            this.isLoading = false;
            this.sendBtn.disabled = false;
            this.input.focus();
        }

        async sendStandard(message, history) {
            const typing = this.showTyping();
            try {
                const res = await fetch(CFG.restUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce':   CFG.nonce,
                    },
                    body: JSON.stringify({
                        message,
                        messages:   history,
                        session_id: this.sessionId,
                    }),
                });
                typing.remove();
                const data = await res.json();
                if (data.success && data.reply) {
                    this.addMessage('bot', data.reply);
                    if (data.urgent) this.showUrgentBanner();
                } else {
                    this.addMessage('bot', '⚠️ ' + (data.message || 'Something went wrong.'));
                }
            } catch (err) {
                typing.remove();
                this.addMessage('bot', '⚠️ Network error. Please try again.');
                console.error('Seedmore error:', err);
            }
        }

        async sendStreaming(message, history) {
            const typing = this.showTyping();
            let botDiv   = null;
            let fullText = '';

            try {
                const res = await fetch(CFG.restUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce':   CFG.nonce,
                    },
                    body: JSON.stringify({
                        message,
                        messages:   history,
                        stream:     true,
                        session_id: this.sessionId,
                    }),
                });

                const reader  = res.body.getReader();
                const decoder = new TextDecoder();
                let buffer = '';
                let lastEvent = '';

                while (true) {
                    const { done, value } = await reader.read();
                    if (done) break;

                    buffer += decoder.decode(value, { stream: true });
                    const lines = buffer.split('\n');
                    buffer = lines.pop();

                    for (const line of lines) {
                        if (line.startsWith('event: ')) {
                            lastEvent = line.slice(7).trim();
                            continue;
                        }

                        if (line.startsWith('data: ')) {
                            try {
                                const payload = JSON.parse(line.slice(6));

                                if (lastEvent === 'error') {
                                    if (typing.parentNode) typing.remove();
                                    this.addMessage('bot', '⚠️ ' + (payload.message || 'An error occurred. Please try again.'));
                                    return;
                                }

                                if (lastEvent === 'token' || payload.text) {
                                    if (!botDiv) {
                                        typing.remove();
                                        botDiv = document.createElement('div');
                                        botDiv.className = 'seedmore-msg seedmore-msg-bot';
                                        this.msgArea.appendChild(botDiv);
                                    }
                                    fullText += payload.text;
                                    botDiv.innerHTML = md(fullText);
                                    this.scrollToBottom();
                                }

                                if (lastEvent === 'done' && payload.urgent) {
                                    this.showUrgentBanner();
                                }
                            } catch (e) { /* skip unparseable */ }
                        }
                    }
                }

                if (typing.parentNode) typing.remove();
                if (fullText) {
                    this.messages.push({ role: 'assistant', content: fullText });
                } else if (!botDiv) {
                    this.addMessage('bot', '⚠️ No response received.');
                }
            } catch (err) {
                if (typing.parentNode) typing.remove();
                this.addMessage('bot', '⚠️ Connection error. Please try again.');
                console.error('Seedmore streaming error:', err);
            }
        }
    }

    // ── Initialize ──────────────────────────────────────────
    async function init() {
        if (CFG.configUrl) {
            try {
                const res  = await fetch(CFG.configUrl);
                const data = await res.json();
                Object.assign(CFG, data);
            } catch (e) { /* fall back to static config */ }
        }
        document.querySelectorAll('.seedmore-chatbot').forEach(el => {
            if (!el.__seedmore) {
                el.__seedmore = new Seedmore(el);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
