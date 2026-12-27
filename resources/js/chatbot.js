import { parseMarkdown } from './chatbot-markdown.js';

/*
 * C-SHIELD Chatbot Widget (PB006 + PB008)
 * Terhubung ke API sesuai kontrak docs/openapi/chatbot.yaml:
 *
 *   GET   /api/chatbot/init                       -> sesi anonim, sambutan, quick reply, riwayat, cookie CSRF
 *   POST  /api/chatbot/messages                   -> kirim pesan (CSRF double-submit: cookie chatbot_csrf + header X-CSRF-TOKEN)
 *   PATCH /api/chatbot/messages/{id}/rating       -> nilai jawaban (PB010)
 *
 * URL endpoint dibaca dari atribut data-init-url / data-messages-url pada #chatbot-root.
 */

const TOOLTIP_DELAY_MS = 2500;
// Harus lebih besar dari GEMINI_TIMEOUT di backend (30 dtk) + waktu menyusun jawaban fallback.
const REQUEST_TIMEOUT_MS = 45000;
const TYPING_MIN_MS = 500; // jeda minimum agar indikator mengetik tidak berkedip

// sessionStorage: sapaan yang ditutup (X) tetap hilang selama sesi browser,
// lalu muncul lagi setelah browser ditutup dan dibuka kembali.
const TOOLTIP_STORAGE_KEY = 'cshield:chatbot:tooltip-dismissed';
// Token sesi disimpan di sessionStorage agar percakapan berlanjut saat pindah halaman,
// dan otomatis hilang saat browser ditutup (sesi berakhir).
const SESSION_STORAGE_KEY = 'cshield:chatbot:session-token';

// Nilai rating yang dikirim ke API untuk tombol umpan balik jawaban bot.
const FEEDBACK_RATING = {
    up: 'helpful',
    down: 'not_helpful',
};

// Label pada kartu sumber, berdasarkan Source.type di kontrak.
const SOURCE_TYPE_LABEL = {
    knowledge_entry: 'Basis pengetahuan',
    article: 'Artikel',
    video: 'Video',
    faq: 'FAQ',
    flyer: 'Flyer',
    webinar: 'Webinar',
};

// PB011: sumber eksternal (bukan konten portal) memakai label sendiri.
const EXTERNAL_SOURCE_LABEL = {
    vulnerability: 'Database kerentanan (NVD/CISA)',
    bssn: 'Peringatan BSSN',
};

// PB010: rating dari API dipetakan ke tombol feedback di template.
const RATING_BUTTON = { helpful: 'up', not_helpful: 'down' };

const ERROR_TEXT = {
    timeout: 'Server terlalu lama merespons. Silakan coba lagi sebentar lagi.',
    network: 'Tidak dapat terhubung ke server. Periksa koneksi internet Anda lalu coba lagi.',
    generic: 'Terjadi gangguan saat memproses pertanyaan Anda. Silakan coba lagi.',
    expired: 'Sesi percakapan telah berakhir. Percakapan dimulai kembali.',
    unavailable: 'Chatbot sedang tidak aktif.',
};

/*  Helpers */

/**
 * Kontrak: teks dari API sudah di-escape HTML (mis. `<` -> `&lt;`).
 * Tetap menyisipkan lewat textContent (anti-XSS), jadi entity dikembalikan
 * ke karakter aslinya dulu supaya tidak tampil sebagai "&lt;".
 * DOMParser tidak mengeksekusi script, sehingga aman.
 */
function decodeEntities(value) {
    return new DOMParser().parseFromString(String(value ?? ''), 'text/html').documentElement.textContent;
}

/**
 * Tulis teks jawaban bot dengan format Markdown-lite yang aman.
 * Node dibangun lewat createTextNode/textContent (tanpa innerHTML) sehingga
 * tag HTML dari jawaban tetap tampil sebagai teks dan tidak bisa mengeksekusi script.
 */
function renderMarkdown(element, value) {
    const fragment = document.createDocumentFragment();

    for (const token of parseMarkdown(value)) {
        if (token.type === 'text') {
            fragment.appendChild(document.createTextNode(token.value));
            continue;
        }

        const node = document.createElement(token.type === 'strong' ? 'strong' : 'em');
        if (token.type === 'strong') node.className = 'font-semibold';
        node.textContent = token.value;
        fragment.appendChild(node);
    }

    element.replaceChildren(fragment);
}

class ApiError extends Error {
    constructor(status, body, { retryAfter = null, timedOut = false } = {}) {
        super(body?.message ?? '');
        this.status = status; // 0 = gagal jaringan / timeout
        this.body = body;
        this.retryAfter = retryAfter; // detik, dari header Retry-After (cadangan bila body tidak memuatnya)
        this.timedOut = timedOut;
    }
}

async function request(url, { method = 'GET', headers = {}, json } = {}) {
    const options = {
        method,
        credentials: 'same-origin', // cookie chatbot_csrf ikut terkirim
        headers: { Accept: 'application/json', ...headers },
    };
    if (json !== undefined) {
        options.headers['Content-Type'] = 'application/json';
        options.body = JSON.stringify(json);
    }
    if (typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function') {
        options.signal = AbortSignal.timeout(REQUEST_TIMEOUT_MS);
    }

    let response;
    try {
        response = await fetch(url, options);
    } catch (error) {
        throw new ApiError(0, null, { timedOut: error?.name === 'TimeoutError' });
    }

    let body = null;
    try { body = await response.json(); } catch (_) { /* body bukan JSON */ }

    if (!response.ok || body?.success === false) {
        const retryAfter = Number.parseInt(response.headers.get('Retry-After') ?? '', 10);
        throw new ApiError(response.status, body, { retryAfter: Number.isFinite(retryAfter) ? retryAfter : null });
    }
    return body;
}

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const readToken = () => {
    try { return sessionStorage.getItem(SESSION_STORAGE_KEY); } catch (_) { return null; }
};
const saveToken = (token) => {
    try { token ? sessionStorage.setItem(SESSION_STORAGE_KEY, token) : sessionStorage.removeItem(SESSION_STORAGE_KEY); } catch (_) { /* abaikan */ }
};

/*  Widget */

function initChatbot() {
    const root = document.querySelector('[data-chatbot]');
    if (!root || root.dataset.chatbotReady) return;
    root.dataset.chatbotReady = 'true';

    const urls = { init: root.dataset.initUrl, messages: root.dataset.messagesUrl };

    const $ = (selector) => root.querySelector(selector);
    const el = {
        launcher: $('[data-chatbot-launcher]'),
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
    const defaultPlaceholder = el.input.placeholder;

    let isOpen = false;
    let isBusy = false; // menunggu response
    let isLocked = false; // dikunci sementara (429) atau permanen sampai reset (503)
    let sessionStarted = false; // init dipanggil saat chat pertama dibuka, bukan di setiap halaman
    let cooldownTimer = null;
    let tooltipTimer = null;
    let session = null; // { token, csrf } -- hanya di memori; token juga di sessionStorage

    /* state input */

    function refreshInputState() {
        const disabled = isBusy || isLocked;
        el.sendBtn.disabled = disabled;
        el.input.disabled = isLocked; // input tetap bisa diketik saat menunggu response
        el.typing.hidden = !isBusy;
        if (isBusy) scrollToBottom();
    }

    function setBusy(busy) {
        isBusy = busy;
        refreshInputState();
    }

    function lock(placeholder) {
        isLocked = true;
        el.input.placeholder = placeholder;
        refreshInputState();
    }

    function unlock() {
        clearInterval(cooldownTimer);
        isLocked = false;
        el.input.placeholder = defaultPlaceholder;
        refreshInputState();
        if (isOpen) el.input.focus();
    }

    /** Kunci input sementara selama `seconds` detik (rate limit 429). */
    function startCooldown(seconds) {
        clearInterval(cooldownTimer);
        let remaining = Math.max(1, Math.ceil(seconds));
        lock(`Coba lagi dalam ${remaining} detik…`);
        cooldownTimer = setInterval(() => {
            remaining -= 1;
            if (remaining <= 0) return unlock();
            el.input.placeholder = `Coba lagi dalam ${remaining} detik…`;
        }, 1000);
    }

    /* rating jawaban (PB010) */

    // Tandai tombol yang dipilih sesuai nilai rating tersimpan ('' = belum dinilai).
    function paintFeedback(feedback, rating) {
        const active = RATING_BUTTON[rating] ?? '';
        feedback.querySelectorAll('[data-feedback-btn]').forEach((btn) => {
            btn.setAttribute('aria-pressed', btn.dataset.feedbackBtn === active ? 'true' : 'false');
        });
    }

    /* render pesan */

    function scrollToBottom() {
        el.messages.scrollTop = el.messages.scrollHeight;
    }

    function mount(node) {
        const first = node.firstElementChild;
        first.classList.add('chatbot-msg-in');
        el.messages.appendChild(node);
        scrollToBottom();
        return first;
    }

    function clearMessages() {
        while (el.messages.children.length > 1) el.messages.lastElementChild.remove(); // sisakan label "Hari ini"
    }

    function disableOldChips() {
        el.messages.querySelectorAll('[data-chips] button').forEach((btn) => {
            btn.disabled = true;
            btn.classList.add('opacity-50', 'cursor-not-allowed');
        });
    }

    function addUserMessage(text) {
        const node = tpl.user.content.cloneNode(true);
        node.querySelector('[data-text]').textContent = text; // textContent: aman dari XSS
        return mount(node);
    }

    /**
     * @param {object} message  ChatMessage dari kontrak ({ content, sources, is_fallback, ... })
     * @param {{quickReplies?: Array<{id:number,label:string}>, withFeedback?: boolean, markdown?: boolean}} options
     */
    function addBotMessage(message, { quickReplies = [], withFeedback = true, markdown = true } = {}) {
        const node = tpl.bot.content.cloneNode(true);
        const content = decodeEntities(message.content);
        if (markdown) {
            renderMarkdown(node.querySelector('[data-text]'), content); // DOM aman: tanpa innerHTML
        } else {
            node.querySelector('[data-text]').textContent = content;
        }

        if (quickReplies.length) {
            const chips = node.querySelector('[data-chips]');
            chips.hidden = false;
            quickReplies.forEach((reply) => {
                const label = decodeEntities(reply.label);
                const chip = tpl.chip.content.firstElementChild.cloneNode(true);
                chip.textContent = label;
                chip.addEventListener('click', () => sendMessage(label));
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
                    EXTERNAL_SOURCE_LABEL[src.type] ?? 'Portal C-SHIELD · ' + (SOURCE_TYPE_LABEL[src.type] ?? 'Sumber');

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

        if (withFeedback && !message.is_fallback && message.id) {
            const feedback = node.querySelector('[data-feedback]');
            const status = node.querySelector('[data-feedback-status]');
            const buttons = Array.from(feedback.querySelectorAll('[data-feedback-btn]'));
            feedback.hidden = false;

            // Tandai tombol sesuai rating yang tersimpan di server (bila ada).
            const showState = (rating) => {
                buttons.forEach((b) => {
                    b.setAttribute('aria-pressed', String(FEEDBACK_RATING[b.dataset.feedbackBtn] === rating));
                });
            };
            showState(message.rating ?? null);

            buttons.forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const rating = FEEDBACK_RATING[btn.dataset.feedbackBtn];
                    // Klik ulang tombol yang sama tidak perlu mengirim request lagi.
                    if (btn.disabled || rating === message.rating) return;

                    buttons.forEach((b) => (b.disabled = true));
                    status.hidden = true;
                    status.classList.remove('text-rose-600');
                    status.classList.add('text-teal-600');

                    try {
                        await postRating(message.id, rating);
                        message.rating = rating;
                        showState(rating);
                        status.textContent = 'Terima kasih atas masukan Anda.';
                        status.hidden = false;
                    } catch (error) {
                        const apiError = error instanceof ApiError ? error : new ApiError(-1, null);
                        status.textContent = apiError.body?.message || 'Penilaian gagal dikirim. Silakan coba lagi.';
                        status.classList.remove('text-teal-600');
                        status.classList.add('text-rose-600');
                        status.hidden = false;
                    } finally {
                        buttons.forEach((b) => (b.disabled = false));
                    }
                });
            });
        }

        return mount(node);
    }

    /** Bubble pesan error/pemberitahuan (gaya merah muda), bukan jawaban bot. */
    function addNotice(text, tone = 'error') {
        const bubble = addBotMessage({ content: text, sources: [] }, { withFeedback: false, markdown: false });
        const textEl = bubble.querySelector('[data-text]');
        textEl.classList.remove('bg-slate-100', 'text-navy-900');
        textEl.classList.add(...(tone === 'error' ? ['bg-rose-50', 'text-rose-800'] : ['bg-amber-50', 'text-amber-800']));
    }

    /*  API */

    /** GET /api/chatbot/init -- membuat sesi baru atau melanjutkan sesi (jika token valid). */
    async function fetchSession(token) {
        const url = new URL(urls.init, window.location.origin);
        if (token) url.searchParams.set('session_token', token);

        const body = await request(url.toString());
        const data = body.data;
        session = { token: data.session_token, csrf: data.csrf_token };
        saveToken(session.token);
        return data;
    }

    /**
     * Kirim request ber-CSRF. Bila CSRF kedaluwarsa (419), segarkan lewat init
     * lalu coba sekali lagi dengan token terbaru.
     */
    async function sendWithCsrf(url, method, payloadFn, canRetry = true) {
        try {
            return await request(url, {
                method,
                headers: { 'X-CSRF-TOKEN': session.csrf },
                json: payloadFn(),
            });
        } catch (error) {
            if (error instanceof ApiError && error.status === 419 && canRetry) {
                await fetchSession(session.token);
                return sendWithCsrf(url, method, payloadFn, false);
            }
            throw error;
        }
    }

    /** POST /api/chatbot/messages -- kirim pertanyaan user (dinamai postChatMessage agar tidak bentrok dengan window.postMessage). */
    function postChatMessage(text) {
        return sendWithCsrf(urls.messages, 'POST', () => ({
            session_token: session.token,
            message: text,
        }));
    }

    /** POST /api/chatbot/messages/{id}/rating -- simpan penilaian jawaban bot. */
    async function postRating(messageId, rating, canRetry = true) {
        try {
            return await request(`${urls.messages}/${messageId}/rating`, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': session.csrf },
                json: { session_token: session.token, rating },
            });
        } catch (error) {
            if (error instanceof ApiError && error.status === 419 && canRetry) {
                await fetchSession(session.token);
                return postRating(messageId, rating, false);
            }
            throw error;
        }
    }

    /* penanganan error  */

    function showApiError(error) {
        const apiMessage = error.body?.message;

        switch (error.status) {
            case 0: // gagal jaringan / timeout
                addNotice(error.timedOut ? ERROR_TEXT.timeout : ERROR_TEXT.network);
                break;
            case 422: // validasi input
                addNotice(apiMessage || 'Pesan tidak valid. Periksa kembali pertanyaan Anda.', 'warning');
                break;
            case 429: { // rate limit
                addNotice(apiMessage || 'Terlalu banyak permintaan. Silakan coba lagi sebentar lagi.', 'warning');
                startCooldown(error.body?.retry_after ?? error.retryAfter ?? 60);
                break;
            }
            case 503: // chatbot dinonaktifkan admin
                addNotice(apiMessage || ERROR_TEXT.unavailable);
                lock('Chatbot sedang tidak aktif');
                break;
            default: // 419 yang tetap gagal, 5xx, dll.
                addNotice(apiMessage || ERROR_TEXT.generic);
        }
    }

    /* alur percakapan */

    /**
     * Mulai/lanjutkan sesi dan render sambutan atau riwayat.
     * @param {{fresh?: boolean, notice?: string}} options  fresh = abaikan sesi lama (mulai baru)
     */
    async function startSession({ fresh = false, notice = null } = {}) {
        clearInterval(cooldownTimer);
        isLocked = false;
        el.input.placeholder = defaultPlaceholder;
        clearMessages();
        setBusy(true);

        if (fresh) saveToken(null);

        try {
            const data = await fetchSession(fresh ? null : readToken());
            const history = data.history ?? [];

            if (notice) addNotice(notice, 'warning');

            if (history.length) {
                // Riwayat jawaban bot tetap bisa dinilai; state tombol mengikuti rating tersimpan.
                history.forEach((m) =>
                    m.role === 'user'
                        ? addUserMessage(decodeEntities(m.content))
                        : addBotMessage(m),
                );
            } else {
                addBotMessage(
                    { content: data.welcome_message, sources: [] },
                    { quickReplies: data.quick_replies ?? [], withFeedback: false },
                );
            }
        } catch (error) {
            session = null;
            showApiError(error instanceof ApiError ? error : new ApiError(-1, null));
        } finally {
            setBusy(false);
        }
    }

    async function sendMessage(rawText) {
        const text = rawText.trim();
        if (!text || isBusy || isLocked) return;

        if (!session) {
            await startSession();
            if (!session) return;
        }

        disableOldChips();
        addUserMessage(text);
        el.input.value = '';
        setBusy(true);

        const startedAt = performance.now();
        try {
            const body = await postChatMessage(text);
            const elapsed = performance.now() - startedAt;
            if (elapsed < TYPING_MIN_MS) await wait(TYPING_MIN_MS - elapsed);
            addBotMessage(body.data.message);
        } catch (error) {
            const apiError = error instanceof ApiError ? error : new ApiError(-1, null);

            if (apiError.status === 404) {
                // Sesi berakhir di server: reset percakapan dan mulai sesi baru.
                await startSession({ fresh: true, notice: ERROR_TEXT.expired });
            } else {
                showApiError(apiError);
            }
        } finally {
            setBusy(false);
            if (isOpen && !isLocked) el.input.focus();
        }
    }

    /* buka / tutup */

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
        if (!sessionStarted) {
            sessionStarted = true;
            startSession();
        }
        scrollToBottom();
        if (!isLocked) el.input.focus({ preventScroll: true });
    }

    function closeChat({ returnFocus = true } = {}) {
        isOpen = false;
        el.window.hidden = true;
        el.launcher.setAttribute('aria-expanded', 'false');
        el.launcher.setAttribute('aria-label', 'Buka chat C-Shield Assistant');
        if (returnFocus) el.launcher.focus();
    }

    /* event  */

    el.launcher.addEventListener('click', () => (isOpen ? closeChat() : openChat()));
    el.closeBtn.addEventListener('click', () => closeChat());
    el.resetBtn.addEventListener('click', () => {
        sessionStarted = true;
        startSession({ fresh: true });
    });
    el.tooltipClose.addEventListener('click', () => hideTooltip(true));

    el.form.addEventListener('submit', (event) => {
        event.preventDefault();
        sendMessage(el.input.value);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && isOpen) closeChat();
    });

    /*  inisialisasi */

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