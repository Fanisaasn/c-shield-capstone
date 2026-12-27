@extends('admin.layouts.app')

@section('title', 'Impor dari Konten')

@section('content')
@php
    $statusLabel = ['indexed' => 'Terindeks', 'pending' => 'Menunggu', 'failed' => 'Gagal'];
    $statusClass = ['indexed' => 'bg-emerald-100 text-emerald-700', 'pending' => 'bg-amber-100 text-amber-700', 'failed' => 'bg-red-100 text-red-700'];
@endphp

<p class="mb-5 text-sm text-slate-500">Pilih artikel, materi belajar, atau flyer yang sudah dipublikasikan untuk dijadikan bahan jawaban chatbot.</p>

<div class="mb-4 flex gap-5 border-b border-slate-200">
    @foreach ($types as $t)
        <a href="{{ route('admin.knowledge.import', ['type' => $t]) }}" class="border-b-2 px-1 pb-2 text-sm font-semibold {{ $type === $t ? 'border-blue-700 text-blue-700' : 'border-transparent text-slate-500 hover:text-slate-700' }}">{{ $sourceLabels[$t] }}</a>
    @endforeach
</div>

<form method="POST" action="{{ route('admin.knowledge.import.store') }}">
    @csrf
    <input type="hidden" name="source_type" value="{{ $type }}">

    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="w-full min-w-[640px] text-left text-sm">
            <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="w-12 px-5 py-3"><input type="checkbox" id="select-all" aria-label="Pilih semua" class="h-4 w-4 rounded accent-blue-700"></th>
                    <th class="px-3 py-3">Judul</th><th class="px-3 py-3">Diperbarui</th><th class="px-3 py-3">Status impor</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($rows as $row)
                    <tr>
                        <td class="px-5 py-3"><input type="checkbox" name="ids[]" value="{{ $row->id }}" class="row-check h-4 w-4 rounded accent-blue-700" aria-label="Pilih {{ $row->title }}"></td>
                        <td class="px-3 py-3 font-medium text-navy-900">{{ $row->title }}</td>
                        <td class="px-3 py-3 text-slate-500">{{ $row->updated_at?->translatedFormat('d M Y') }}</td>
                        <td class="px-3 py-3">
                            @if ($row->status)
                                <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $statusClass[$row->status] ?? 'bg-slate-100 text-slate-600' }}">Sudah diimpor · {{ $statusLabel[$row->status] ?? $row->status }}</span>
                            @else
                                <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600">Belum diimpor</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-5 py-10 text-center text-slate-500">Belum ada {{ strtolower($sourceLabels[$type]) }} yang dipublikasikan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @error('ids') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror

    <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
        <p class="text-xs text-slate-500">Konten yang sudah diimpor akan diperbarui dan diindeks ulang jika teksnya berubah.</p>
        <div class="flex gap-2">
            <a href="{{ route('admin.knowledge.index') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-navy-900 hover:bg-slate-50">Batal</a>
            <button type="submit" name="all" value="1" onclick="return confirm('Impor semua {{ strtolower($sourceLabels[$type]) }}? Entri yang sumbernya sudah dihapus atau tidak dipublikasikan ikut dihapus.')" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-navy-900 hover:bg-slate-50">Impor semua</button>
            <button type="submit" class="rounded-lg bg-teal-500 px-4 py-2 text-sm font-semibold text-navy-950 hover:bg-teal-400">Impor &amp; indeks yang dipilih</button>
        </div>
    </div>
</form>
@endsection

@push('scripts')
<script>
    document.getElementById('select-all').addEventListener('change', (e) => {
        document.querySelectorAll('.row-check').forEach((c) => (c.checked = e.target.checked));
    });
</script>
@endpush