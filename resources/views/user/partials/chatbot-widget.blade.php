@php
    $botIcon = fn (string $class) => '<svg viewBox="0 0 32 32" fill="none" class="'.$class.'" aria-hidden="true"><path d="M16 9V6.2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><circle cx="16" cy="5" r="1.7" fill="currentColor"/><rect x="6" y="9" width="20" height="16" rx="5" fill="currentColor"/><rect x="3.8" y="14.5" width="2.2" height="5.5" rx="1.1" fill="currentColor"/><rect x="26" y="14.5" width="2.2" height="5.5" rx="1.1" fill="currentColor"/><circle cx="11.8" cy="16" r="1.8" fill="#8be9f5"/><circle cx="20.2" cy="16" r="1.8" fill="#8be9f5"/><path d="M13 20.2c1.8 1.7 4.2 1.7 6 0" stroke="#8be9f5" stroke-width="1.6" stroke-linecap="round"/></svg>';
@endphp
{{--
    C-SHIELD Chatbot Widget (PB006)
    Hanya markup + class Tailwind. Style khusus ada di resources/css/chatbot.css,
    perilaku ada di resources/js/chatbot.js.
--}}
<div id="chatbot-root" data-chatbot
     data-init-url="{{ url('/api/chatbot/init') }}"
     data-messages-url="{{ url('/api/chatbot/messages') }}"
     class="fixed bottom-6 right-6 z-[60] flex flex-col items-end gap-5">

    {{-- JENDELA CHAT --}}
    <section id="chatbot-window"
             data-chatbot-window
             role="dialog"
             aria-modal="false"
             aria-labelledby="chatbot-title"
             hidden
             class="chatbot-window flex flex-col overflow-hidden border border-slate-200 bg-white shadow-2xl shadow-navy-900/20">

        {{-- Header --}}
        <header class="flex items-center gap-3 border-b border-slate-200 bg-white px-4 py-3">
            <div class="relative shrink-0">
                <span class="flex h-10 w-10 items-center justify-center rounded-full bg-teal-500 text-navy-950">
                    {!! $botIcon('h-6 w-6') !!}
                </span>
                <span class="absolute -bottom-0.5 -right-0.5 h-3 w-3 rounded-full border-2 border-white bg-emerald-500"></span>
            </div>
            <div class="min-w-0 flex-1">
                <h2 id="chatbot-title" class="truncate font-heading text-sm font-bold text-navy-900">C-Shield Assistant</h2>
                <p class="truncate text-xs text-slate-500">Online &middot; Asisten keamanan siber Kota Cimahi</p>
            </div>
            <button type="button" data-chatbot-reset aria-label="Mulai percakapan baru" title="Mulai percakapan baru"
                    class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-slate-100 text-slate-600 transition hover:bg-slate-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-500">
                <svg viewBox="0 0 24 24" fill="none" class="h-4 w-4"><path d="M4 12a8 8 0 1 0 2.6-5.9M4 4v4h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
            <button type="button" data-chatbot-close aria-label="Tutup chat" title="Tutup chat"
                    class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-slate-100 text-slate-600 transition hover:bg-slate-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-500">
                <svg viewBox="0 0 24 24" fill="none" class="h-4 w-4"><path d="m6 6 12 12M18 6 6 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
            </button>
        </header>

        {{-- Daftar pesan --}}
        <div id="chatbot-messages" data-chatbot-messages role="log" aria-live="polite" aria-relevant="additions"
             class="chatbot-scroll flex-1 space-y-4 overflow-y-auto bg-white px-4 py-4">
            <p class="text-center text-[11px] text-slate-400">Hari ini</p>
            {{-- Pesan diisi oleh JavaScript --}}
        </div>

        {{-- Indikator mengetik (ditampilkan/disembunyikan oleh JS) --}}
        <div data-chatbot-typing hidden class="flex items-end gap-2 bg-white px-4 pb-3">
            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-teal-500 text-navy-950">{!! $botIcon('h-4 w-4') !!}</span>
            <div class="inline-flex items-center gap-1 rounded-2xl rounded-bl-md bg-slate-100 px-3.5 py-3" role="status" aria-label="Asisten sedang mengetik">
                <span class="chatbot-dot h-1.5 w-1.5 rounded-full bg-slate-400"></span>
                <span class="chatbot-dot h-1.5 w-1.5 rounded-full bg-slate-400"></span>
                <span class="chatbot-dot h-1.5 w-1.5 rounded-full bg-slate-400"></span>
            </div>
        </div>

        {{-- Pengingat data pribadi --}}
        <div class="border-t border-slate-200 bg-white px-4 pt-3">
            <div class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] leading-snug text-amber-800">
                <svg viewBox="0 0 24 24" fill="none" class="mt-px h-3.5 w-3.5 shrink-0"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/><path d="M12 8v5M12 16v.01" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                <p>Jangan memasukkan data pribadi (NIK, kata sandi, nomor rekening, kode OTP) di percakapan ini.</p>
            </div>
        </div>

        {{-- Form input --}}
        <form data-chatbot-form autocomplete="off" class="flex items-center gap-2 bg-white px-4 pb-1 pt-3">
            <label for="chatbot-input" class="sr-only">Ketik pertanyaan Anda</label>
            <input id="chatbot-input" data-chatbot-input type="text" maxlength="500" placeholder="Ketik pertanyaan Anda..."
                   class="min-w-0 flex-1 rounded-full border-0 bg-slate-100 px-4 py-2.5 text-sm text-navy-900 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-teal-500">
            <button type="submit" data-chatbot-send aria-label="Kirim pesan"
                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-teal-500 text-navy-950 transition hover:bg-teal-400 focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">
                <svg viewBox="0 0 24 24" fill="none" class="h-4 w-4"><path d="M21 3 10 14M21 3l-7 18-4-7-7-4 18-7Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
        </form>
        <p class="bg-white px-4 pb-3 pt-1 text-center text-[10px] text-slate-400">C-Shield Assistant bisa keliru. Periksa informasi penting di sumber resmi.</p>
    </section>

    {{-- TOOLTIP SAPAAN --}}
    {{-- Ditutup dengan X -> tersimpan di sessionStorage, muncul lagi setelah browser ditutup & dibuka kembali. --}}
    <div data-chatbot-tooltip hidden class="chatbot-tooltip relative mr-1 w-[17rem] max-w-[calc(100vw-2rem)] rounded-2xl bg-white py-4 pl-5 pr-11 shadow-xl shadow-navy-950/30">
        <button type="button" data-chatbot-tooltip-close aria-label="Tutup sapaan"
                class="absolute right-3.5 top-3.5 inline-flex h-6 w-6 items-center justify-center rounded text-slate-400 transition hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-500">
            <svg viewBox="0 0 24 24" fill="none" class="h-4 w-4"><path d="m6 6 12 12M18 6 6 18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
        </button>
        <p class="text-sm leading-snug text-slate-500">
            <strong class="block font-bold text-navy-900">Ada pertanyaan seputar</strong>
            keamanan siber? Tanya saya.
        </p>
        <span class="chatbot-tooltip-tail absolute -bottom-2 right-9 h-3 w-4 bg-white"></span>
    </div>

    {{-- TOMBOL MENGAMBANG --}}
    <button type="button" id="chatbot-launcher" data-chatbot-launcher
            aria-label="Buka chat C-Shield Assistant" aria-controls="chatbot-window" aria-expanded="false"
            class="chatbot-launcher relative flex h-16 w-16 items-center justify-center rounded-full bg-teal-500 text-navy-950 transition hover:scale-105 hover:bg-teal-400 focus:outline-none focus-visible:outline-2 focus-visible:outline-offset-[14px] focus-visible:outline-teal-300">
        <span data-chatbot-icon-open>{!! $botIcon('h-10 w-10') !!}</span>
        <svg data-chatbot-icon-close hidden viewBox="0 0 24 24" fill="none" class="h-6 w-6"><path d="m6 6 12 12M18 6 6 18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
        <span data-chatbot-badge class="absolute -right-1 -top-1 h-4 w-4 rounded-full border-[3px] border-white bg-green-500"></span>
    </button>

    {{-- TEMPLATE (dikloning oleh JS) --}}
    <template id="chatbot-tpl-bot">
        <div class="flex items-start gap-2">
            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-teal-500 text-navy-950">{!! $botIcon('h-4 w-4') !!}</span>
            <div class="min-w-0 max-w-[85%]">
                <div data-text class="whitespace-pre-line break-words rounded-2xl rounded-tl-md bg-slate-100 px-3.5 py-2.5 text-sm leading-relaxed text-navy-900"></div>
                <div data-chips class="mt-2 flex flex-wrap gap-2" hidden></div>
                <div data-sources hidden class="mt-3">
                    <p class="mb-1.5 text-[11px] font-semibold text-slate-500">Sumber rujukan</p>
                    <div data-sources-list class="space-y-2"></div>
                </div>
                <div data-feedback hidden class="mt-2 text-[11px] text-slate-500">
                    <div class="flex flex-wrap items-center gap-2">
                        <span>Apakah jawaban ini membantu?</span>
                        <button type="button" data-feedback-btn="up" aria-pressed="false" aria-label="Membantu" title="Membantu" class="inline-flex items-center gap-1 rounded-full border border-slate-200 px-2 py-1 font-medium text-slate-600 transition hover:border-teal-500 hover:bg-teal-50 hover:text-teal-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-500 disabled:cursor-wait disabled:opacity-60 aria-pressed:border-teal-500 aria-pressed:bg-teal-50 aria-pressed:text-teal-700">
                            <svg viewBox="0 0 24 24" fill="none" class="h-3.5 w-3.5"><path d="M7 11v9H4v-9h3Zm0 0 4-7a2 2 0 0 1 2 2v3h5.5a1.5 1.5 0 0 1 1.5 1.8l-1.3 6.5a2 2 0 0 1-2 1.7H7" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" stroke-linecap="round"/></svg>
                            <span>Membantu</span>
                        </button>
                        <button type="button" data-feedback-btn="down" aria-pressed="false" aria-label="Tidak Membantu" title="Tidak Membantu" class="inline-flex items-center gap-1 rounded-full border border-slate-200 px-2 py-1 font-medium text-slate-600 transition hover:border-rose-500 hover:bg-rose-50 hover:text-rose-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400 disabled:cursor-wait disabled:opacity-60 aria-pressed:border-rose-500 aria-pressed:bg-rose-50 aria-pressed:text-rose-700">
                            <svg viewBox="0 0 24 24" fill="none" class="h-3.5 w-3.5 rotate-180"><path d="M7 11v9H4v-9h3Zm0 0 4-7a2 2 0 0 1 2 2v3h5.5a1.5 1.5 0 0 1 1.5 1.8l-1.3 6.5a2 2 0 0 1-2 1.7H7" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" stroke-linecap="round"/></svg>
                            <span>Tidak Membantu</span>
                        </button>
                    </div>
                    <p data-feedback-error hidden class="mt-1 text-rose-600"></p>
                </div>
            </div>
        </div>
    </template>

    <template id="chatbot-tpl-user">
        <div class="flex justify-end">
            <div data-text class="max-w-[85%] whitespace-pre-line break-words rounded-2xl rounded-br-md bg-navy-900 px-3.5 py-2.5 text-sm leading-relaxed text-white"></div>
        </div>
    </template>

    <template id="chatbot-tpl-chip">
        <button type="button" class="rounded-full border border-teal-500 bg-white px-3 py-1.5 text-xs font-medium text-teal-700 transition hover:bg-teal-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-500"></button>
    </template>

    <template id="chatbot-tpl-source">
        <a target="_blank" rel="noopener noreferrer" class="flex items-center gap-3 rounded-xl border border-slate-200 bg-white p-2 transition hover:border-teal-500 hover:bg-slate-50">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-navy-900 text-teal-400">
                <svg viewBox="0 0 24 24" fill="none" class="h-4 w-4"><path d="M12 3 5 6v5c0 4.4 3 7.6 7 8.7 4-1.1 7-4.3 7-8.7V6l-7-3Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
            </span>
            <span class="min-w-0 flex-1">
                <span data-title class="block truncate text-xs font-semibold text-navy-900"></span>
                <span data-meta class="block truncate text-[11px] text-slate-500"></span>
            </span>
            <svg viewBox="0 0 24 24" fill="none" class="h-3.5 w-3.5 shrink-0 text-teal-600"><path d="M7 17 17 7M9 7h8v8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </a>
    </template>
</div>