@extends('admin.layouts.app')

@section('title', 'Knowledge Base & FAQ')

@section('content')
@php
    $statusLabel = ['indexed' => 'Terindeks', 'pending' => 'Menunggu', 'failed' => 'Gagal'];
    $statusClass = ['indexed' => 'bg-emerald-100 text-emerald-700', 'pending' => 'bg-amber-100 text-amber-700', 'failed' => 'bg-red-100 text-red-700'];
    $tab = fn ($key, $label, $count) => '<a href="'.e(route('admin.knowledge.index', array_filter(['type' => $key, 'q' => request('q'), 'status' => request('status')]))).'" class="border-b-2 px-1 pb-2 text-sm font-semibold '.(($type ?? null) === $key ? 'border-blue-700 text-blue-700' : 'border-transparent text-slate-500 hover:text-slate-700').'">'.e($label).' ('.$count.')</a>';
@endphp

<div class="mb-5 flex flex-wrap items-center justify-between gap-3">
    <p class="text-sm text-slate-500">Kelola bahan jawaban chatbot dan FAQ quick reply yang tampil di widget portal.</p>
    <div class="flex gap-2">
        <a href="{{ route('admin.knowledge.import') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-navy-900 hover:bg-slate-50">Impor dari Konten</a>
        <a href="{{ route('admin.knowledge.create') }}" class="rounded-lg bg-teal-500 px-4 py-2 text-sm font-semibold text-navy-950 hover:bg-teal-400">+ Tambah Entri</a>
    </div>
</div>

<div class="mb-4 flex flex-wrap items-end justify-between gap-3 border-b border-slate-200">
    <div class="flex gap-5">
        {!! $tab(null, 'Semua', $counts->sum()) !!}
        {!! $tab('content', 'Konten', $counts['content'] ?? 0) !!}
        {!! $tab('faq', 'FAQ', $counts['faq'] ?? 0) !!}
    </div>
    <form method="GET" class="mb-2 flex gap-2">
        @if ($type) <input type="hidden" name="type" value="{{ $type }}"> @endif
        <input type="search" name="q" value="{{ $search }}" placeholder="Cari judul entri..." class="w-52 rounded-lg text-sm">
        <select name="status" onchange="this.form.submit()" class="rounded-lg text-sm">
            <option value="">Semua status</option>
            @foreach ($statusLabel as $key => $label) <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option> @endforeach
        </select>
    </form>
</div>

<div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
    <table class="w-full min-w-[860px] text-left text-sm">
        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
            <tr>
                <th class="px-5 py-3">Judul</th><th class="px-3 py-3">Tipe</th><th class="px-3 py-3">Sumber</th>
                <th class="px-3 py-3">Quick reply</th><th class="px-3 py-3">Aktif</th><th class="px-3 py-3">Status indeks</th><th class="px-5 py-3 text-right">Aksi</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @forelse ($items as $item)
                <tr>
                    <td class="px-5 py-3 font-medium text-navy-900">{{ $item->title }}</td>
                    <td class="px-3 py-3"><span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $item->type === 'faq' ? 'bg-cyan-100 text-cyan-700' : 'bg-slate-100 text-slate-600' }}">{{ $item->type === 'faq' ? 'FAQ' : 'Konten' }}</span></td>
                    <td class="px-3 py-3 text-slate-500">{{ $sourceLabels[$item->source_type] ?? $item->source_type }}</td>
                    <td class="px-3 py-3 {{ $item->is_quick_reply ? 'font-semibold text-cyan-700' : 'text-slate-400' }}">{{ $item->is_quick_reply ? 'Ya' : '–' }}</td>
                    <td class="px-3 py-3">
                        <form method="POST" action="{{ route('admin.knowledge.toggle', $item) }}">@csrf @method('PATCH')
                            <button type="submit" role="switch" aria-checked="{{ $item->is_active ? 'true' : 'false' }}" aria-label="Aktif" class="relative inline-flex h-5 w-9 items-center rounded-full transition {{ $item->is_active ? 'bg-teal-500' : 'bg-slate-300' }}">
                                <span class="inline-block h-4 w-4 rounded-full bg-white transition {{ $item->is_active ? 'translate-x-[18px]' : 'translate-x-0.5' }}"></span>
                            </button>
                        </form>
                    </td>
                    <td class="px-3 py-3">
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $statusClass[$item->index_status] ?? 'bg-slate-100 text-slate-600' }}" @if ($item->index_error) title="{{ $item->index_error }}" @endif>{{ $statusLabel[$item->index_status] ?? $item->index_status }}</span>
                        @if ($item->index_status !== 'indexed')
                            <form method="POST" action="{{ route('admin.knowledge.reindex', $item) }}" class="ml-2 inline">@csrf
                                <button type="submit" class="text-xs font-medium text-blue-700 hover:underline">Proses ulang</button>
                            </form>
                        @endif
                    </td>
                    <td class="px-5 py-3 text-right">
                        <a href="{{ route('admin.knowledge.edit', $item) }}" class="font-medium text-teal-700 hover:underline">Edit</a>
                        <button type="button" data-delete-url="{{ route('admin.knowledge.destroy', $item) }}" data-delete-title="{{ $item->title }}" class="ml-3 font-medium text-red-600 hover:underline">Hapus</button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="px-5 py-10 text-center text-slate-500">Belum ada entri. Tambahkan FAQ manual atau impor dari artikel, materi belajar, dan flyer.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $items->links() }}</div>

<dialog id="delete-dialog" class="m-auto w-full max-w-md rounded-xl p-0 backdrop:bg-slate-900/50">
    <form method="POST" id="delete-form" class="p-6">@csrf @method('DELETE')
        <h2 class="font-heading text-base font-bold text-navy-900">Hapus entri ini?</h2>
        <p class="mt-2 text-sm text-slate-600"><span id="delete-title" class="font-semibold"></span> beserta potongan teksnya akan dihapus dan tidak lagi dipakai chatbot. Tindakan ini tidak bisa dibatalkan.</p>
        <div class="mt-6 flex justify-end gap-2">
            <button type="button" onclick="this.closest('dialog').close()" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-navy-900 hover:bg-slate-50">Batal</button>
            <button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">Hapus entri</button>
        </div>
    </form>
</dialog>
@endsection

@push('scripts')
<script>
    const dialog = document.getElementById('delete-dialog');
    document.querySelectorAll('[data-delete-url]').forEach((btn) => btn.addEventListener('click', () => {
        document.getElementById('delete-form').action = btn.dataset.deleteUrl;
        document.getElementById('delete-title').textContent = btn.dataset.deleteTitle;
        dialog.showModal();
    }));
</script>
@endpush