@extends('admin.layouts.app')
@section('title', 'Data Kerentanan & Peringatan BSSN')
@section('content')
@php
    $sevClass = ['Critical' => 'bg-red-100 text-red-700', 'High' => 'bg-orange-100 text-orange-700', 'Medium' => 'bg-amber-100 text-amber-700', 'Low' => 'bg-emerald-100 text-emerald-700', 'Unknown' => 'bg-slate-100 text-slate-600'];
    $srcClass = ['cisa_kev' => 'bg-blue-100 text-blue-700', 'nvd' => 'bg-slate-100 text-slate-600', 'bssn' => 'bg-cyan-100 text-cyan-700'];
    $logClass = ['success' => 'bg-emerald-100 text-emerald-700', 'failed' => 'bg-red-100 text-red-700', 'running' => 'bg-blue-100 text-blue-700'];
    $logLabel = ['success' => 'Berhasil', 'failed' => 'Gagal', 'running' => 'Berjalan'];
    $isRunning = $running->isNotEmpty();
@endphp

<div class="flex flex-wrap items-center justify-between gap-3">
    <p class="text-sm text-slate-500">Data ini menjadi bahan jawaban chatbot untuk pertanyaan kerentanan terkini.</p>
    <div class="flex gap-2">
        <a href="{{ route('admin.chatbot.vulnerabilities.create') }}" class="rounded-md border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-navy-900 hover:bg-slate-50">Tambah Peringatan BSSN</a>
        <button type="button" id="sync-btn" @disabled($isRunning) class="rounded-md bg-teal-500 px-4 py-2 text-sm font-semibold text-navy-950 hover:bg-teal-400 disabled:cursor-not-allowed disabled:opacity-60">{{ $isRunning ? 'Sedang berjalan...' : 'Sinkronkan Sekarang' }}</button>
    </div>
</div>
<p id="sync-msg" class="mt-3 hidden rounded-lg px-4 py-3 text-sm" role="status"></p>

<div class="mt-5 grid gap-4 sm:grid-cols-3">
    @foreach ($sourceLabels as $key => $label)
        <div class="rounded-xl border border-slate-200 bg-white p-5">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $label }}</p>
            <p class="mt-1 font-heading text-2xl font-bold text-navy-900">{{ number_format($counts[$key] ?? 0, 0, ',', '.') }}</p>
            <p class="mt-1 text-xs text-slate-500">
                @if ($key === 'bssn') Diinput manual oleh admin
                @elseif (! empty($lastSuccess[$key])) Sinkron terakhir: {{ \Illuminate\Support\Carbon::parse($lastSuccess[$key])->timezone(config('app.timezone'))->translatedFormat('d M Y, H:i') }}
                @else Belum pernah disinkronkan @endif
            </p>
        </div>
    @endforeach
</div>
<p class="mt-2 text-xs text-slate-400">Sinkronisasi otomatis CISA KEV &amp; NVD berjalan setiap hari pukul {{ $scheduleAt }}.</p>

<form method="GET" class="mt-5 flex flex-wrap items-center gap-2">
    <input type="search" name="q" value="{{ $search }}" placeholder="Cari CVE, judul, atau produk..." class="w-64 rounded-md text-sm">
    <select name="source" onchange="this.form.submit()" class="rounded-md text-sm">
        <option value="">Semua sumber</option>
        @foreach ($sourceLabels as $key => $label) <option value="{{ $key }}" @selected($source === $key)>{{ $label }}</option> @endforeach
    </select>
    <select name="severity" onchange="this.form.submit()" class="rounded-md text-sm">
        <option value="">Semua keparahan</option>
        @foreach ($severities as $s) <option value="{{ $s }}" @selected($severity === $s)>{{ $s }}</option> @endforeach
    </select>
</form>

<div class="mt-4 overflow-x-auto rounded-xl border border-slate-200 bg-white">
    <table class="min-w-full text-left text-sm">
        <thead class="bg-slate-50 text-xs uppercase text-slate-500">
            <tr><th class="px-4 py-3">CVE ID</th><th class="px-4 py-3">Judul / Produk</th><th class="px-4 py-3">Keparahan</th><th class="px-4 py-3">CVSS</th><th class="px-4 py-3">Sumber</th><th class="px-4 py-3">Tanggal</th><th class="px-4 py-3"></th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @forelse ($items as $item)
                <tr>
                    <td class="whitespace-nowrap px-4 py-3 font-medium {{ $item->cve_id ? 'text-blue-700' : 'text-slate-400' }}">{{ $item->cve_id ?? '–' }}</td>
                    <td class="px-4 py-3"><p class="font-medium text-navy-900">{{ $item->title }}</p><p class="text-xs text-slate-500">{{ $item->product }}@if ($item->vendor) · {{ $item->vendor }}@endif</p></td>
                    <td class="px-4 py-3"><span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $sevClass[$item->severity] ?? $sevClass['Unknown'] }}">{{ $item->severity }}</span></td>
                    <td class="px-4 py-3 font-semibold">{{ $item->cvss_score !== null ? $item->cvss_score : '–' }}</td>
                    <td class="px-4 py-3"><span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $srcClass[$item->source] ?? 'bg-slate-100 text-slate-600' }}">{{ $sourceLabels[$item->source] ?? $item->source }}</span></td>
                    <td class="whitespace-nowrap px-4 py-3 text-slate-500">{{ $item->published_date?->translatedFormat('d M Y') ?? '–' }}</td>
                    <td class="whitespace-nowrap px-4 py-3 text-right">
                        @if ($item->source === 'bssn')
                            <a class="mr-3 text-teal-700" href="{{ route('admin.chatbot.vulnerabilities.edit', $item) }}">Edit</a>
                            <form class="inline" method="POST" action="{{ route('admin.chatbot.vulnerabilities.destroy', $item) }}">@csrf @method('DELETE')
                                <button onclick="return confirm('Hapus peringatan BSSN ini? Chatbot tidak akan lagi memakainya sebagai bahan jawaban.')" class="text-red-600">Hapus</button>
                            </form>
                        @elseif ($item->source_url)
                            <a class="text-slate-500 hover:text-teal-700" href="{{ $item->source_url }}" target="_blank" rel="noopener">Detail ↗</a>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="px-4 py-8 text-center text-slate-400">Belum ada data. Klik “Sinkronkan Sekarang” atau tambahkan peringatan BSSN.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $items->links() }}</div>

<h2 class="mt-8 font-heading text-base font-bold text-navy-900">Log Sinkronisasi</h2>
<div class="mt-3 overflow-x-auto rounded-xl border border-slate-200 bg-white">
    <table class="min-w-full text-left text-sm">
        <thead class="bg-slate-50 text-xs uppercase text-slate-500">
            <tr><th class="px-4 py-3">Sumber</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">Baru</th><th class="px-4 py-3">Diperbarui</th><th class="px-4 py-3">Mulai</th><th class="px-4 py-3">Selesai</th><th class="px-4 py-3">Pesan</th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @forelse ($logs as $log)
                <tr>
                    <td class="px-4 py-3 font-medium">{{ $sourceLabels[$log->source] ?? $log->source }}</td>
                    <td class="px-4 py-3"><span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $logClass[$log->status] ?? 'bg-slate-100 text-slate-600' }}">{{ $logLabel[$log->status] ?? $log->status }}</span></td>
                    <td class="px-4 py-3">+{{ $log->records_added }}</td>
                    <td class="px-4 py-3">{{ $log->records_updated }}</td>
                    <td class="whitespace-nowrap px-4 py-3 text-slate-500">{{ $log->started_at?->translatedFormat('d M Y, H:i') }}</td>
                    <td class="whitespace-nowrap px-4 py-3 text-slate-500">{{ $log->finished_at?->translatedFormat('H:i') ?? '–' }}</td>
                    <td class="px-4 py-3 text-xs {{ $log->status === 'failed' ? 'text-red-600' : 'text-slate-500' }}">{{ $log->message ?? '–' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="px-4 py-6 text-center text-slate-400">Belum ada riwayat sinkronisasi.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection

@push('scripts')
<script>
    const btn = document.getElementById('sync-btn');
    const msg = document.getElementById('sync-msg');
    let polling = null;

    const show = (text, kind) => {
        msg.textContent = text;
        msg.className = 'mt-3 rounded-lg px-4 py-3 text-sm ' + ({ ok: 'bg-emerald-50 text-emerald-700', warn: 'bg-amber-50 text-amber-800', err: 'bg-red-50 text-red-700' }[kind]);
    };

    const poll = () => {
        btn.disabled = true;
        btn.textContent = 'Sedang berjalan...';
        if (polling) return;
        polling = setInterval(async () => {
            try {
                const res = await fetch(@json(route('admin.chatbot.vulnerabilities.status')), { headers: { Accept: 'application/json' } });
                const data = await res.json();
                if (data.running.length === 0) { clearInterval(polling); window.location.reload(); }
            } catch (e) { /* coba lagi pada interval berikutnya */ }
        }, 4000);
    };

    btn.addEventListener('click', async () => {
        btn.disabled = true;
        btn.textContent = 'Menjadwalkan...';
        try {
            const res = await fetch(@json(route('admin.chatbot.vulnerabilities.sync')), {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) },
            });
            const data = await res.json().catch(() => ({}));
            if (res.status === 202) { show('Sinkronisasi dijadwalkan dan berjalan di latar belakang. Halaman akan diperbarui otomatis saat selesai.', 'ok'); poll(); return; }
            if (res.status === 409) { show(data.message || 'Sinkronisasi masih berjalan.', 'warn'); poll(); return; }
            if (res.status === 429) show('Terlalu sering menekan tombol. Coba lagi sebentar lagi.', 'warn');
            else show(data.message || 'Gagal memulai sinkronisasi. Coba lagi.', 'err');
        } catch (e) {
            show('Tidak dapat terhubung ke server. Periksa koneksi Anda.', 'err');
        }
        btn.disabled = false;
        btn.textContent = 'Sinkronkan Sekarang';
    });

    @if ($isRunning) poll(); @endif
</script>
@endpush