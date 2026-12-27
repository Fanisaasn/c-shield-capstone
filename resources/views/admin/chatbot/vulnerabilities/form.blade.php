@extends('admin.layouts.app')
@section('title', $item->exists ? 'Edit Peringatan BSSN' : 'Tambah Peringatan BSSN')
@section('content')
@php $in = fn ($f) => 'mt-1 w-full rounded-md '.($errors->has($f) ? '!border-red-500' : 'border-slate-300'); @endphp
<form method="POST" action="{{ $item->exists ? route('admin.chatbot.vulnerabilities.update', $item) : route('admin.chatbot.vulnerabilities.store') }}" class="max-w-3xl space-y-5 rounded-xl border border-slate-200 bg-white p-6">
    @csrf @if ($item->exists) @method('PUT') @endif

    <div>
        <label class="text-sm font-medium" for="title">Judul peringatan <span class="text-red-600">*</span></label>
        <input id="title" name="title" value="{{ old('title', $item->title) }}" class="{{ $in('title') }}">
        @error('title')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
    </div>

    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <label class="text-sm font-medium" for="product">Produk terdampak <span class="text-red-600">*</span></label>
            <input id="product" name="product" value="{{ old('product', $item->product) }}" class="{{ $in('product') }}">
            @error('product')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="text-sm font-medium" for="vendor">Vendor <span class="text-slate-400">(opsional)</span></label>
            <input id="vendor" name="vendor" value="{{ old('vendor', $item->vendor) }}" class="{{ $in('vendor') }}">
            @error('vendor')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="text-sm font-medium" for="severity">Tingkat keparahan <span class="text-red-600">*</span></label>
            <select id="severity" name="severity" class="{{ $in('severity') }}">
                <option value="">Pilih...</option>
                @foreach ($severities as $s) <option value="{{ $s }}" @selected(old('severity', $item->severity) === $s)>{{ $s }}</option> @endforeach
            </select>
            @error('severity')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="text-sm font-medium" for="cvss_score">Skor CVSS <span class="text-slate-400">(0–10, opsional)</span></label>
            <input id="cvss_score" name="cvss_score" inputmode="decimal" value="{{ old('cvss_score', $item->cvss_score) }}" class="{{ $in('cvss_score') }}">
            @error('cvss_score')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="text-sm font-medium" for="published_date">Tanggal <span class="text-red-600">*</span></label>
            <input id="published_date" type="date" name="published_date" max="{{ now()->toDateString() }}" value="{{ old('published_date', $item->published_date?->toDateString()) }}" class="{{ $in('published_date') }}">
            @error('published_date')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="text-sm font-medium" for="cve_id">CVE ID <span class="text-slate-400">(opsional)</span></label>
            <input id="cve_id" name="cve_id" placeholder="CVE-2026-12345" value="{{ old('cve_id', $item->cve_id) }}" class="{{ $in('cve_id') }}">
            @error('cve_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
    </div>

    <div>
        <label class="text-sm font-medium" for="description">Ringkasan <span class="text-red-600">*</span></label>
        <textarea id="description" name="description" rows="5" class="{{ $in('description') }}">{{ old('description', $item->description) }}</textarea>
        @error('description')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
    </div>

    <div>
        <label class="text-sm font-medium" for="recommendation">Langkah mitigasi <span class="text-slate-400">(opsional)</span></label>
        <textarea id="recommendation" name="recommendation" rows="3" class="{{ $in('recommendation') }}">{{ old('recommendation', $item->recommendation) }}</textarea>
        @error('recommendation')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
    </div>

    <div>
        <label class="text-sm font-medium" for="source_url">Tautan sumber <span class="text-slate-400">(opsional)</span></label>
        <input id="source_url" type="url" name="source_url" placeholder="https://www.bssn.go.id/..." value="{{ old('source_url', $item->source_url) }}" class="{{ $in('source_url') }}">
        @error('source_url')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
    </div>

    <div class="flex gap-3"><button class="rounded-md bg-teal-500 px-4 py-2 text-sm font-semibold text-navy-950">Simpan</button><a href="{{ route('admin.chatbot.vulnerabilities.index') }}" class="px-4 py-2 text-sm text-slate-600">Batal</a></div>
</form>
@endsection