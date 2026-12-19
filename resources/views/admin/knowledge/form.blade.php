@extends('admin.layouts.app')

@section('title', $item->exists ? 'Edit Entri Knowledge Base' : 'Tambah Entri Knowledge Base')

@section('content')
@php $type = old('type', $item->type); @endphp
<div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
    <form method="POST" action="{{ $item->exists ? route('admin.knowledge.update', $item) : route('admin.knowledge.store') }}" class="space-y-5 rounded-xl border border-slate-200 bg-white p-6">
        @csrf
        @if ($item->exists) @method('PUT') @endif

        <div>
            <label for="title" class="mb-1.5 block text-sm font-semibold">Judul <span class="text-red-600">*</span></label>
            <input id="title" name="title" value="{{ old('title', $item->title) }}" class="w-full rounded-lg text-sm @error('title') !border-red-500 @enderror">
            @error('title') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </div>

        <div>
            <span class="mb-1.5 block text-sm font-semibold">Tipe entri <span class="text-red-600">*</span></span>
            <div class="inline-flex rounded-lg bg-slate-100 p-1">
                @foreach (['content' => 'Konten', 'faq' => 'FAQ'] as $value => $label)
                    <label class="cursor-pointer">
                        <input type="radio" name="type" value="{{ $value }}" class="peer sr-only" @checked($type === $value)>
                        <span class="block rounded-md px-6 py-1.5 text-sm font-medium text-slate-500 peer-checked:bg-white peer-checked:font-semibold peer-checked:text-blue-700 peer-checked:shadow-sm peer-focus-visible:ring-2 peer-focus-visible:ring-teal-500">{{ $label }}</span>
                    </label>
                @endforeach
            </div>
        </div>

        <div>
            <label for="content" class="mb-1.5 block text-sm font-semibold">Isi teks <span class="text-red-600">*</span></label>
            <textarea id="content" name="content" rows="9" class="w-full rounded-lg text-sm">{{ old('content', $item->content) }}</textarea>
            @error('content') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            <p class="mt-1 text-xs text-slate-500">Teks dipecah otomatis menjadi potongan kecil saat indexing.</p>
        </div>

        <div>
            <label for="source_url" class="mb-1.5 block text-sm font-semibold">Sumber (opsional)</label>
            <input id="source_url" name="source_url" value="{{ old('source_url', $item->source_url) }}" class="w-full rounded-lg text-sm" placeholder="https://... atau /artikel/...">
            @error('source_url') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </div>

        <div class="space-y-3">
            <label class="flex items-center gap-3 text-sm">
                <input type="checkbox" name="is_active" value="1" class="h-4 w-4 rounded accent-teal-600" @checked(old('is_active', $item->exists ? $item->is_active : true))>
                Aktif — entri dipakai sebagai bahan jawaban chatbot
            </label>
            <label id="quick-reply-row" class="flex items-center gap-3 text-sm {{ $type === 'faq' ? '' : 'hidden' }}">
                <input type="checkbox" name="is_quick_reply" value="1" class="h-4 w-4 rounded accent-teal-600" @checked(old('is_quick_reply', $item->is_quick_reply))>
                Tampilkan sebagai quick reply di widget chatbot
            </label>
        </div>

        <div class="flex justify-end gap-2 border-t border-slate-100 pt-5">
            <a href="{{ route('admin.knowledge.index') }}" class="rounded-lg border border-slate-300 px-5 py-2 text-sm font-semibold text-navy-900 hover:bg-slate-50">Batal</a>
            <button type="submit" class="rounded-lg bg-teal-500 px-5 py-2 text-sm font-semibold text-navy-950 hover:bg-teal-400">Simpan entri</button>
        </div>
    </form>

    <aside class="space-y-4">
        @if ($item->exists && $item->index_status === 'failed')
            <div class="rounded-xl border-l-4 border-red-500 bg-white p-5 text-sm">
                <p class="font-semibold">Indexing gagal</p>
                <p class="mt-1 text-slate-600">{{ $item->index_error }}</p>
                <p class="mt-2 text-xs text-slate-500">Entri ini belum dipakai chatbot. Simpan ulang atau gunakan “Proses ulang” di daftar.</p>
            </div>
        @endif
        @if ($item->exists && $item->source_type !== 'manual')
            <div class="rounded-xl border-l-4 border-amber-400 bg-white p-5 text-sm">
                <p class="font-semibold">Diimpor dari {{ $sourceLabels[$item->source_type] ?? $item->source_type }}</p>
                <p class="mt-1 text-slate-600">Perubahan di sini akan tertimpa saat konten sumbernya diimpor ulang.</p>
            </div>
        @endif
        <div class="rounded-xl border border-slate-200 bg-white p-5 text-sm">
            <p class="font-heading font-bold text-navy-900">Setelah disimpan</p>
            <ol class="mt-3 list-decimal space-y-2 pl-5 text-slate-600">
                <li>Entri tersimpan dengan status <b>Menunggu</b>.</li>
                <li>Teks dipecah dan dibuatkan embedding di latar belakang.</li>
                <li>Status berubah menjadi <b>Terindeks</b>, lalu entri dipakai chatbot.</li>
            </ol>
            <p class="mt-3 text-xs text-slate-500">Mengubah status aktif atau quick reply saja tidak memicu indexing ulang.</p>
        </div>
    </aside>
</div>
@endsection

@push('scripts')
<script>
    const row = document.getElementById('quick-reply-row');
    document.querySelectorAll('input[name="type"]').forEach((r) => r.addEventListener('change', () => {
        row.classList.toggle('hidden', document.querySelector('input[name="type"]:checked').value !== 'faq');
    }));
</script>
@endpush