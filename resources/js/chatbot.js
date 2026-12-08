/*
 * C-SHIELD Chatbot Widget (PB006)
 * Perilaku UI widget. Belum terhubung ke API: semua data berasal dari dummy,
 * tetapi bentuknya MENGIKUTI KONTRAK docs/openapi/chatbot.yaml 
 *
 *   GET  /api/chatbot/init      -> { success, data: { session_token, csrf_token,
 *                                     welcome_message, quick_replies[{id,label}], history[] } }
 *   POST /api/chatbot/messages  -> { success, data: { message: ChatMessage, session } }
 *
 * Saat integrasi API (task berikutnya) ganti isi `fetchInit()` dan
 * `fetchBotReply()` dengan fetch() sungguhan. Fungsi render tidak perlu diubah.
 */

const TYPING_DELAY_MS = { min: 900, max: 1600 };
const TOOLTIP_DELAY_MS = 2500;

const TOOLTIP_STORAGE_KEY = 'cshield:chatbot:tooltip-dismissed';

/* Data dummy (sesuai kontrak) */

const DUMMY_INIT = {
    success: true,
    data: {
        session_token: '5f0c2a9b1d4e7f836a0b9c8d7e6f5a4b3c2d1e0f9a8b7c6d5e4f3a2b1c0d9e8f',
        csrf_token: '5vJ8mQ2rT9wX4yZ1aB3cD6eF0gH7iK2lM5nO8pQ1r',
        welcome_message:
            'Halo, saya C-Shield Assistant.\n' +
            'Saya bisa membantu menjawab pertanyaan seputar keamanan siber, tips aman berinternet, dan layanan C-SHIELD.\n' +
            'Mau mulai dari mana?',
        quick_replies: [
            { id: 1, label: 'Cara membuat kata sandi kuat' },
            { id: 2, label: 'Mengenali email phishing' },
            { id: 3, label: 'Tips aman Wi-Fi publik' },
            { id: 4, label: 'Ikut Self-Assessment' },
        ],
        history: [],
    },
};

// Setiap item = isi `message` (ChatMessage) tanpa field yang diisi otomatis (id, role, dst.)
const DUMMY_REPLIES = [
    {
        keywords: ['phishing', 'penipuan', 'email'],
        content:
            'Waspadai email dengan alamat pengirim yang aneh, tautan mencurigakan, dan permintaan data yang mendesak. ' +
            'Jangan klik tautan sebelum memeriksa alamat aslinya.',
        intent: 'knowledge',
        sources: [{ type: 'article', id: 3, title: 'Mengenali Ciri-Ciri Email dan Pesan Phishing', url: '#' }],
    },
    {
        keywords: ['sandi', 'password', 'akun'],
        content:
            'Gunakan kata sandi minimal 12 karakter dengan kombinasi huruf, angka, dan simbol. ' +
            'Hindari memakai sandi yang sama di banyak akun, dan aktifkan verifikasi dua langkah (2FA).',
        intent: 'knowledge',
        sources: [{ type: 'article', id: 5, title: 'Panduan Membuat Kata Sandi yang Kuat', url: '#' }],
    },
    {
        keywords: ['wifi', 'wi-fi', 'publik'],
        content:
            'Di Wi-Fi publik, hindari login ke akun penting seperti perbankan. ' +
            'Gunakan VPN bila perlu, pastikan situs memakai HTTPS, dan matikan fitur sambung otomatis.',
        intent: 'knowledge',
        sources: [{ type: 'flyer', id: 2, title: 'Tips Aman Menggunakan Wi-Fi Publik', url: '#' }],
    },
    {
        keywords: ['privasi', 'data pribadi', 'nik'],
        content:
            'Bagikan data pribadi seperlunya saja. Periksa pengaturan privasi di media sosial dan jangan unggah foto KTP atau dokumen sensitif.',
        intent: 'knowledge',
        sources: [{ type: 'knowledge_entry', id: 7, title: 'Privasi Data Pribadi', url: null }],
    },
    {
        keywords: ['assessment', 'self'],
        content:
            'Self-Assessment membantu Anda mengukur tingkat kesadaran keamanan siber. Buka menu "Self Assessment" di bagian atas halaman untuk memulai.',
        intent: 'knowledge',
        sources: [],
    },
];

const DUMMY_FALLBACK = {
    content:
        'Maaf, saya belum menemukan jawaban untuk pertanyaan itu. Coba tanyakan seputar kata sandi, phishing, Wi-Fi publik, atau privasi data.',
    intent: 'fallback',
    sources: [],
    is_fallback: true,
};

// Label pada kartu sumber, berdasarkan Source.type di kontrak.
const SOURCE_TYPE_LABEL = {
    knowledge_entry: 'Basis pengetahuan',
    article: 'Artikel',
    video: 'Video',
    flyer: 'Flyer',
    webinar: 'Webinar',
};

let dummyMessageId = 0;
let dummyQuestionCount = 0;

/** Pengganti sementara GET /api/chatbot/init. */
function fetchInit(/* sessionToken = null */) {
    return Promise.resolve(DUMMY_INIT);
}

/**
 * Pengganti sementara POST /api/chatbot/messages.
 * Versi asli kelak: kirim { session_token, message } dengan header X-CSRF-TOKEN.
 */
function fetchBotReply(/* sessionToken, */ message) {
    const text = message.toLowerCase();
    const match = DUMMY_REPLIES.find((item) => item.keywords.some((k) => text.includes(k)));
    const delay = TYPING_DELAY_MS.min + Math.random() * (TYPING_DELAY_MS.max - TYPING_DELAY_MS.min);
    const started = performance.now();

    return new Promise((resolve) =>
        setTimeout(() => {
            const base = match ?? DUMMY_FALLBACK;
            dummyQuestionCount += 1;
            resolve({
                success: true,
                data: {
                    message: {
                        id: ++dummyMessageId,
                        role: 'assistant',
                        content: base.content,
                        intent: base.intent,
                        detected_product: null,
                        sources: base.sources,
                        is_fallback: Boolean(base.is_fallback),
                        response_time_ms: Math.round(performance.now() - started),
                        created_at: new Date().toISOString(),
                    },
                    session: { question_count: dummyQuestionCount, last_activity_at: new Date().toISOString() },
                },
            });
        }, delay),
    );
}

/**
 * Kontrak: teks dari API sudah di-escape HTML (mis. `<` -> `&lt;`).
 * Tetap menyisipkan lewat textContent (anti-XSS), jadi entity dikembalikan
 * ke karakter aslinya dulu supaya tidak tampil sebagai "&lt;".
 * DOMParser tidak mengeksekusi script, sehingga aman.
 */
function decodeEntities(value) {
    return new DOMParser().parseFromString(String(value ?? ''), 'text/html').documentElement.textContent;
}

/* Widget */

function initChatbot() {
    const root = document.querySelector('[data-chatbot]');
    if (!root || root.dataset.chatbotReady) return;
    root.dataset.chatbotReady = 'true';

    const $ = (selector) => root.querySelector(selector);
    const el = {
        launcher: $('[data-chatbot-launcher]'),
        iconOpen: $('[data-chatbot-icon-open]'),
        iconClose: $('[data-chatbot-icon-close]'),
        badge: $('[data-chatbot-badge]'),
        window: $('[data-chatbot-window]'),
        closeBtn: $('[data-chatbot-close]'),
        resetBtn: $('[data-chatbot-reset]'),
        messages: $('[data-chatbot-messages]'),
        typing: $('[data-chatbot-typing]'),
        form: $('[data-chatbot-form]'),
        input: $('[data-chatbot-input]'),
        sendBtn: $('[data-chatbot-send]'),
        tooltip: $('[data-chatbot-tooltip]'),
        tooltipClose: $('[data-chatbot-tooltip-close]'),
    };
    const tpl = {
        bot: document.getElementById('chatbot-tpl-bot'),
        user: document.getElementById('chatbot-tpl-user'),
        chip: document.getElementById('chatbot-tpl-chip'),
        source: document.getElementById('chatbot-tpl-source'),
    };

    let isOpen = false;
    let isBusy = false;
    let tooltipTimer = null;
    let session = null; // { session_token, csrf_token } - simpan di memori saja (sesuai kontrak)

    /* helpers */

    const scrollToBottom = () => {
        el.messages.scrollTop = el.messages.scrollHeight;
    };

    const setBusy = (busy) => {
        isBusy = busy;
        el.typing.hidden = !busy;
        el.sendBtn.disabled = busy;
        if (busy) scrollToBottom();
    };

    const disableOldChips = () => {
        el.messages.querySelectorAll('[data-chips] button').forEach((btn) => {
            btn.disabled = true;
            btn.classList.add('opacity-50', 'cursor-not-allowed');
        });
    };

    const mount = (node) => {
        node.firstElementChild.classList.add('chatbot-msg-in');
        el.messages.appendChild(node);
        scrollToBottom();
    };

    /* render pesan */

    function addUserMessage(text) {
        const node = tpl.user.content.cloneNode(true);
        node.querySelector('[data-text]').textContent = text; // textContent: aman dari XSS
        mount(node);
    }

    /**
     * @param {object} message  ChatMessage dari kontrak ({ content, sources, ... })
     * @param {{quickReplies?: Array<{id:number,label:string}>, withFeedback?: boolean}} options
     */
    function addBotMessage(message, { quickReplies = [], withFeedback = true } = {}) {
        const node = tpl.bot.content.cloneNode(true);
        node.querySelector('[data-text]').textContent = decodeEntities(message.content);

        if (quickReplies.length) {
            const chips = node.querySelector('[data-chips]');
            chips.hidden = false;
            quickReplies.forEach((reply) => {
                const chip = tpl.chip.content.firstElementChild.cloneNode(true);
                chip.textContent = decodeEntities(reply.label);
                chip.addEventListener('click', () => sendMessage(decodeEntities(reply.label)));
                chips.appendChild(chip);
            });
        }

        const sources = message.sources ?? [];
        if (sources.length) {
            const wrap = node.querySelector('[data-sources]');
            const list = node.querySelector('[data-sources-list]');
            wrap.hidden = false;
            sources.forEach((src) => {
                const card = tpl.source.content.firstElementChild.cloneNode(true);
                card.querySelector('[data-title]').textContent = decodeEntities(src.title);
                card.querySelector('[data-meta]').textContent =
                    'Portal C-SHIELD · ' + (SOURCE_TYPE_LABEL[src.type] ?? 'Sumber');

                if (src.url) {
                    card.href = src.url;
                } else {
                    // `url` boleh null di kontrak: tampilkan sebagai kartu biasa (tidak bisa diklik).
                    card.removeAttribute('href');
                    card.removeAttribute('target');
                    card.classList.add('cursor-default', 'hover:border-slate-200', 'hover:bg-white');
                    card.lastElementChild.remove(); // ikon panah
                }
                list.appendChild(card);
            });
        }

        if (withFeedback && !message.is_fallback) {
            const feedback = node.querySelector('[data-feedback]');
            feedback.hidden = false;
            feedback.querySelectorAll('[data-feedback-btn]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    feedback.querySelectorAll('[data-feedback-btn]').forEach((b) => b.setAttribute('aria-pressed', 'false'));
                    btn.setAttribute('aria-pressed', 'true');
                    // Hanya tampilan untuk saat ini.
                });
            });
        }

        mount(node);
    }

    /* alur percakapan */

    async function startSession() {
        while (el.messages.children.length > 1) el.messages.lastElementChild.remove(); // sisakan label "Hari ini"
        setBusy(true);
        try {
            const res = await fetchInit(); // sesi baru, bisa kirim token lama untuk melanjutkan
            const { session_token, csrf_token, welcome_message, quick_replies, history } = res.data;
            session = { session_token, csrf_token };

            (history ?? []).forEach((m) =>
                m.role === 'user' ? addUserMessage(decodeEntities(m.content)) : addBotMessage(m, { withFeedback: false }),
            );
            if (!history?.length) {
                addBotMessage({ content: welcome_message, sources: [] }, { quickReplies: quick_replies, withFeedback: false });
            }
        } catch (error) {
            addBotMessage(
                { content: 'Chatbot belum dapat dimuat. Silakan muat ulang halaman.', sources: [] },
                { withFeedback: false },
            );
        } finally {
            setBusy(false);
        }
    }

    async function sendMessage(rawText) {
        const text = rawText.trim();
        if (!text || isBusy) return;

        disableOldChips();
        addUserMessage(text);
        el.input.value = '';
        setBusy(true);

        try {
            const res = await fetchBotReply(text);
            addBotMessage(res.data.message);
        } catch (error) {
            // Tampilkan `message` dari ErrorResponse (404/419/422/429/503).
            addBotMessage(
                { content: 'Terjadi gangguan saat memproses pertanyaan Anda. Silakan coba lagi.', sources: [] },
                { withFeedback: false },
            );
        } finally {
            setBusy(false);
            if (isOpen) el.input.focus();
        }
    }

    /* ---------- buka / tutup ---------- */

    function hideTooltip(persist = false) {
        clearTimeout(tooltipTimer);
        el.tooltip.hidden = true;
        if (persist) {
            try { sessionStorage.setItem(TOOLTIP_STORAGE_KEY, '1'); } catch (_) { /* abaikan */ }
        }
    }

    function openChat() {
        isOpen = true;
        hideTooltip(true);
        el.window.hidden = false;
        el.launcher.setAttribute('aria-expanded', 'true');
        el.launcher.setAttribute('aria-label', 'Tutup chat C-Shield Assistant');
        el.iconOpen.hidden = true;
        el.iconClose.hidden = false;
        el.badge.hidden = true;
        scrollToBottom();
        el.input.focus({ preventScroll: true });
    }

    function closeChat({ returnFocus = true } = {}) {
        isOpen = false;
        el.window.hidden = true;
        el.launcher.setAttribute('aria-expanded', 'false');
        el.launcher.setAttribute('aria-label', 'Buka chat C-Shield Assistant');
        el.iconOpen.hidden = false;
        el.iconClose.hidden = true;
        el.badge.hidden = false;
        if (returnFocus) el.launcher.focus();
    }

    /* event */

    el.launcher.addEventListener('click', () => (isOpen ? closeChat() : openChat()));
    el.closeBtn.addEventListener('click', () => closeChat());
    el.resetBtn.addEventListener('click', startSession);
    el.tooltipClose.addEventListener('click', () => hideTooltip(true));

    el.form.addEventListener('submit', (event) => {
        event.preventDefault();
        sendMessage(el.input.value);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && isOpen) closeChat();
    });

    /* inisialisasi */

    startSession();

    let tooltipDismissed = false;
    try { tooltipDismissed = sessionStorage.getItem(TOOLTIP_STORAGE_KEY) === '1'; } catch (_) { /* abaikan */ }
    if (!tooltipDismissed) {
        tooltipTimer = setTimeout(() => {
            if (!isOpen) el.tooltip.hidden = false;
        }, TOOLTIP_DELAY_MS);
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initChatbot);
} else {
    initChatbot();
}