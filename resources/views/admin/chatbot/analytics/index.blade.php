
@extends('admin.layouts.app')

@section('title', 'Log & Analitik Chatbot')

@section('content')
@php
    $intentLabel = [
        'knowledge' => 'Pengetahuan',
        'vulnerability' => 'Kerentanan',
        'out_of_topic' => 'Di luar topik',
        'fallback' => 'Fallback',
    ];

    $intentClass = [
        'knowledge' => 'bg-blue-100 text-blue-700',
        'vulnerability' => 'bg-orange-100 text-orange-700',
        'out_of_topic' => 'bg-slate-100 text-slate-600',
        'fallback' => 'bg-amber-100 text-amber-700',
    ];
@endphp

{{-- Status chatbot --}}
<div class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-5">
    <div>
        <p class="font-heading text-sm font-bold text-navy-900">
            Status Chatbot
            <span class="ml-2 rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $enabled ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600' }}">
                {{ $enabled ? 'Aktif' : 'Nonaktif' }}
            </span>
        </p>
        <p class="mt-1 text-sm text-slate-500">
            Jika dinonaktifkan, widget di portal menampilkan pesan bahwa chatbot sedang tidak tersedia.
        </p>
    </div>

    <form method="POST"
          action="{{ route('admin.chatbot.analytics.toggle') }}"
          @if ($enabled)
              onsubmit="return confirm('Nonaktifkan chatbot? Pengunjung portal tidak bisa bertanya sampai diaktifkan lagi.')"
          @endif>
        @csrf
        <button type="submit"
                role="switch"
                aria-checked="{{ $enabled ? 'true' : 'false' }}"
                aria-label="Aktifkan atau nonaktifkan chatbot"
                class="relative inline-flex h-6 w-11 items-center rounded-full transition {{ $enabled ? 'bg-teal-500' : 'bg-slate-300' }}">
            <span class="inline-block h-5 w-5 rounded-full bg-white shadow transition {{ $enabled ? 'translate-x-[22px]' : 'translate-x-0.5' }}"></span>
        </button>
    </form>
</div>

<p id="stats-error" class="mt-4 hidden rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">
    Statistik belum dapat dimuat. Muat ulang halaman atau coba lagi nanti.
</p>

{{-- Kartu ringkasan --}}
<div class="mt-4 grid gap-4 sm:grid-cols-3">
    @foreach ([
        'sessions' => 'Total sesi',
        'questions' => 'Total pertanyaan',
        'helpful' => 'Jawaban membantu',
    ] as $id => $label)
        <div class="rounded-xl border border-slate-200 bg-white p-5">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">
                {{ $label }}
            </p>
            <p id="stat-{{ $id }}" class="mt-1 font-heading text-2xl font-bold text-navy-900">
                –
            </p>
        </div>
    @endforeach
</div>

{{-- Diagram statistik --}}
<div class="mt-4 grid gap-4 lg:grid-cols-3">
    @foreach ([
        'perday' => 'Pertanyaan per hari',
        'topics' => 'Topik / produk terpopuler',
        'rating' => 'Rating jawaban',
    ] as $id => $label)
        <div class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="font-heading text-sm font-bold text-navy-900">
                {{ $label }}
            </h2>
            <div id="{{ $id }}-wrap" class="relative mt-3 h-56">
                <canvas id="{{ $id }}"></canvas>
            </div>
            <p id="{{ $id }}-empty" class="mt-3 hidden py-20 text-center text-sm text-slate-400">
                Belum ada data percakapan.
            </p>
        </div>
    @endforeach
</div>

{{-- Log percakapan anonim --}}
<div class="mt-6 flex flex-wrap items-end justify-between gap-3">
    <h2 class="font-heading text-base font-bold text-navy-900">
        Log Percakapan Anonim
    </h2>

    <form method="GET" class="flex flex-wrap items-end gap-2">
        <label class="text-xs font-medium text-slate-500">
            Dari
            <input type="date" name="from" value="{{ $from }}" class="mt-1 block rounded-md text-sm">
        </label>

        <label class="text-xs font-medium text-slate-500">
            Sampai
            <input type="date" name="to" value="{{ $to }}" class="mt-1 block rounded-md text-sm">
        </label>

        <label class="text-xs font-medium text-slate-500">
            Rating
            <select name="rating" class="mt-1 block rounded-md text-sm">
                <option value="">Semua rating</option>
                <option value="helpful" @selected($rating === 'helpful')>Membantu</option>
                <option value="not_helpful" @selected($rating === 'not_helpful')>Tidak membantu</option>
                <option value="none" @selected($rating === 'none')>Belum dinilai</option>
            </select>
        </label>

        <button class="rounded-md bg-teal-500 px-4 py-2.5 text-sm font-semibold text-navy-950 hover:bg-teal-400">
            Terapkan
        </button>

        @if ($from || $to || $rating)
            <a href="{{ route('admin.chatbot.analytics.index') }}" class="px-2 py-2.5 text-sm text-slate-600">
                Reset
            </a>
        @endif
    </form>
</div>

@error('to')
    <p class="mt-2 text-xs text-red-600">{{ $message }}</p>
@enderror

<div class="mt-3 overflow-x-auto rounded-xl border border-slate-200 bg-white">
    <table class="min-w-full text-left text-sm">
        <thead class="bg-slate-50 text-xs uppercase text-slate-500">
            <tr>
                <th class="px-4 py-3">Waktu</th>
                <th class="px-4 py-3">Pertanyaan</th>
                <th class="px-4 py-3">Intent</th>
                <th class="px-4 py-3">Produk</th>
                <th class="px-4 py-3">Rating</th>
                <th class="px-4 py-3">Respons</th>
                <th class="px-4 py-3">Fallback</th>
            </tr>
        </thead>

        <tbody class="divide-y divide-slate-100">
            @forelse ($logs as $log)
                <tr class="align-top">
                    <td class="whitespace-nowrap px-4 py-3 text-slate-500">
                        {{ $log->created_at?->translatedFormat('d M Y, H:i') }}
                    </td>

                    <td class="max-w-md px-4 py-3">
                        <p class="font-medium text-navy-900">
                            {{ \Illuminate\Support\Str::limit($log->question ?? '(pertanyaan tidak ditemukan)', 140) }}
                        </p>

                        <details class="mt-1 text-xs text-slate-500">
                            <summary class="cursor-pointer text-teal-700">Lihat jawaban</summary>
                            <p class="mt-1 whitespace-pre-line">{{ $log->content }}</p>
                        </details>
                    </td>

                    <td class="px-4 py-3">
                        @if ($log->intent)
                            <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $intentClass[$log->intent] ?? 'bg-slate-100 text-slate-600' }}">
                                {{ $intentLabel[$log->intent] ?? $log->intent }}
                            </span>
                        @else
                            –
                        @endif
                    </td>

                    <td class="px-4 py-3 text-slate-600">
                        {{ $log->detected_product ?? '–' }}
                    </td>

                    <td class="whitespace-nowrap px-4 py-3 text-xs font-semibold {{ $log->rating === 'helpful' ? 'text-emerald-700' : ($log->rating === 'not_helpful' ? 'text-red-600' : 'text-slate-400') }}">
                        {{ ['helpful' => 'Membantu', 'not_helpful' => 'Tidak membantu'][$log->rating] ?? '–' }}
                    </td>

                    <td class="whitespace-nowrap px-4 py-3 text-slate-500">
                        {{ $log->response_time_ms !== null ? number_format($log->response_time_ms / 1000, 1, ',', '.') . ' dtk' : '–' }}
                    </td>

                    <td class="px-4 py-3 {{ $log->is_fallback ? 'font-semibold text-amber-700' : 'text-slate-400' }}">
                        {{ $log->is_fallback ? 'Ya' : 'Tidak' }}
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="px-4 py-8 text-center text-slate-400">
                        {{ ($from || $to || $rating) ? 'Tidak ada log yang cocok dengan filter.' : 'Belum ada data percakapan.' }}
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-4">
    {{ $logs->links() }}
</div>

<p class="mt-2 text-xs text-slate-400">
    Log bersifat anonim: tidak menampilkan identitas, alamat IP, maupun token sesi pengguna.
</p>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.0/dist/chart.umd.min.js"></script>

<script>
(async () => {
    const $ = (id) => document.getElementById(id);
    const fmt = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);

    const showEmpty = (id, message) => {
        $(id + '-wrap').classList.add('hidden');
        const element = $(id + '-empty');
        element.classList.remove('hidden');
        element.textContent = message;
    };

    let data = {};
    let failed = false;

    try {
        const response = await fetch(@json(route('admin.chatbot.stats')), {
            headers: {
                Accept: 'application/json'
            }
        });

        if (!response.ok) {
            throw new Error('Gagal mengambil statistik');
        }

        const json = await response.json();
        data = json.data ?? json;
    } catch (error) {
        failed = true;
        $('stats-error').classList.remove('hidden');
    }

    // Mengikuti struktur respons ChatbotStatsService PB014.
    const sessions = Number(data.sessions?.total ?? 0);
    const totalQuestions = Number(data.total_questions ?? 0);

    const days = (data.questions_per_day ?? []).map((item) => ({
        label: String(item.date ?? ''),
        value: Number(item.total ?? 0)
    }));

    const topics = (data.topics ?? []).map((item) => ({
        label: String(item.topic ?? 'Lainnya'),
        value: Number(item.total ?? 0)
    }));

    const products = (data.top_products ?? []).map((item) => ({
        label: String(item.product ?? 'Lainnya'),
        value: Number(item.total ?? 0)
    }));

    // Gabungkan data topik dan produk untuk diagram.
    const popularItems = [...topics, ...products]
        .sort((a, b) => b.value - a.value)
        .slice(0, 10);

    const rating = data.rating ?? {};
    const helpful = Number(rating.helpful ?? 0);
    const notHelpful = Number(rating.not_helpful ?? 0);
    const helpfulPercentage = rating.helpful_percentage;

    $('stat-sessions').textContent = failed ? '–' : fmt(sessions);
    $('stat-questions').textContent = failed ? '–' : fmt(totalQuestions);
    $('stat-helpful').textContent = failed || helpfulPercentage === null || helpfulPercentage === undefined
        ? '–'
        : Math.round(Number(helpfulPercentage)) + '%';

    const emptyText = failed
        ? 'Statistik belum tersedia.'
        : 'Belum ada data percakapan.';

    const chartOptions = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: {
                display: false
            }
        }
    };

    // Grafik pertanyaan per hari.
    if (!failed && days.length && totalQuestions > 0) {
        new Chart($('perday'), {
            type: 'line',
            data: {
                labels: days.map((item) => item.label),
                datasets: [{
                    data: days.map((item) => item.value),
                    borderColor: '#2AB7CA',
                    backgroundColor: 'rgba(42,183,202,.15)',
                    fill: true,
                    tension: 0.3
                }]
            },
            options: {
                ...chartOptions,
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            precision: 0
                        }
                    }
                }
            }
        });
    } else {
        showEmpty('perday', emptyText);
    }

    // Grafik topik dan produk terpopuler.
    if (!failed && popularItems.length) {
        new Chart($('topics'), {
            type: 'bar',
            data: {
                labels: popularItems.map((item) => item.label),
                datasets: [{
                    data: popularItems.map((item) => item.value),
                    backgroundColor: '#2AB7CA',
                    borderRadius: 4
                }]
            },
            options: {
                ...chartOptions,
                indexAxis: 'y',
                scales: {
                    x: {
                        beginAtZero: true,
                        ticks: {
                            precision: 0
                        }
                    }
                }
            }
        });
    } else {
        showEmpty('topics', emptyText);
    }

    // Grafik perbandingan rating.
    if (!failed && (helpful + notHelpful) > 0) {
        new Chart($('rating'), {
            type: 'doughnut',
            data: {
                labels: ['Membantu', 'Tidak membantu'],
                datasets: [{
                    data: [helpful, notHelpful],
                    backgroundColor: ['#10B981', '#EF4444']
                }]
            },
            options: {
                ...chartOptions,
                plugins: {
                    legend: {
                        display: true,
                        position: 'bottom'
                    }
                }
            }
        });
    } else {
        showEmpty('rating', failed
            ? emptyText
            : 'Belum ada jawaban yang dinilai.');
    }
})();
</script>
@endpush
