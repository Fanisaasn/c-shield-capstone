<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Flyer;
use App\Models\KnowledgeEntry;
use App\Models\LearningMaterial;
use App\Support\KnowledgeIngestionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * PB012: kelola knowledge base & FAQ chatbot.
 *
 * Semua perubahan teks lewat KnowledgeIngestionService supaya entri
 * otomatis diindeks ulang (IndexKnowledgeEntryJob) di latar belakang.
 */
class KnowledgeEntryController extends Controller
{
    public const SOURCE_LABELS = [
        'manual' => 'Manual',
        'article' => 'Artikel',
        'learning_material' => 'Materi Belajar',
        'flyer' => 'Flyer',
    ];

    public function index(Request $request)
    {
        $type = $request->query('type');
        $status = $request->query('status');
        $search = trim((string) $request->query('q'));

        $items = KnowledgeEntry::query()
            ->when(in_array($type, ['content', 'faq'], true), fn ($q) => $q->where('type', $type))
            ->when(in_array($status, [KnowledgeEntry::STATUS_PENDING, KnowledgeEntry::STATUS_INDEXED, KnowledgeEntry::STATUS_FAILED], true), fn ($q) => $q->where('index_status', $status))
            ->when($search !== '', fn ($q) => $q->where('title', 'like', '%'.$search.'%'))
            ->latest()
            ->paginate(12)
            ->withQueryString();

        $counts = KnowledgeEntry::query()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');

        return view('admin.knowledge.index', [
            'items' => $items,
            'counts' => $counts,
            'type' => $type,
            'status' => $status,
            'search' => $search,
            'sourceLabels' => self::SOURCE_LABELS,
        ]);
    }

    public function create()
    {
        return view('admin.knowledge.form', ['item' => new KnowledgeEntry, 'sourceLabels' => self::SOURCE_LABELS]);
    }

    public function store(Request $request, KnowledgeIngestionService $knowledge): RedirectResponse
    {
        $knowledge->save($this->validated($request));

        return redirect()->route('admin.knowledge.index')
            ->with('success', 'Entri disimpan. Proses indexing berjalan di latar belakang.');
    }

    public function edit(KnowledgeEntry $item)
    {
        return view('admin.knowledge.form', ['item' => $item, 'sourceLabels' => self::SOURCE_LABELS]);
    }

    public function update(Request $request, KnowledgeEntry $item, KnowledgeIngestionService $knowledge): RedirectResponse
    {
        $knowledge->save($this->validated($request), $item);

        return redirect()->route('admin.knowledge.index')
            ->with('success', 'Entri diperbarui. Jika teksnya berubah, indexing dijadwalkan ulang.');
    }

    public function destroy(KnowledgeEntry $item, KnowledgeIngestionService $knowledge): RedirectResponse
    {
        $knowledge->delete($item);

        return redirect()->route('admin.knowledge.index')->with('success', 'Entri dan potongan teksnya berhasil dihapus.');
    }

    /** Aktif/nonaktif tanpa mengindeks ulang (teks tidak berubah). */
    public function toggle(KnowledgeEntry $item, KnowledgeIngestionService $knowledge): RedirectResponse
    {
        $knowledge->save(['is_active' => ! $item->is_active], $item);

        return back()->with('success', $item->is_active ? 'Entri diaktifkan.' : 'Entri dinonaktifkan.');
    }

    /** Proses ulang entri yang gagal atau menunggu terlalu lama. */
    public function reindex(KnowledgeEntry $item, KnowledgeIngestionService $knowledge): RedirectResponse
    {
        $knowledge->queueIndexing($item);

        return back()->with('success', 'Indexing dijadwalkan ulang.');
    }

    public function importForm(Request $request)
    {
        $type = $request->query('type', 'article');
        abort_unless(in_array($type, KnowledgeIngestionService::SOURCE_TYPES, true), 404);

        return view('admin.knowledge.import', [
            'type' => $type,
            'rows' => $this->sourceRows($type),
            'sourceLabels' => self::SOURCE_LABELS,
            'types' => KnowledgeIngestionService::SOURCE_TYPES,
        ]);
    }

    public function importStore(Request $request, KnowledgeIngestionService $knowledge): RedirectResponse
    {
        $type = $request->validate([
            'source_type' => ['required', Rule::in(KnowledgeIngestionService::SOURCE_TYPES)],
        ])['source_type'];

        if ($request->boolean('all')) {
            $r = $knowledge->importAll($type);
            $message = "Impor selesai: {$r['created']} baru, {$r['updated']} diperbarui, {$r['unchanged']} tidak berubah, {$r['deleted']} dihapus.";

            return redirect()->route('admin.knowledge.index')->with('success', $message);
        }

        $ids = $request->validate(
            ['ids' => ['required', 'array'], 'ids.*' => ['integer']],
            ['ids.required' => 'Pilih minimal satu konten untuk diimpor.'],
        )['ids'];

        $done = 0;
        $skipped = 0;
        foreach ($ids as $id) {
            $knowledge->importFrom($type, (int) $id) ? $done++ : $skipped++;
        }

        $redirect = redirect()->route('admin.knowledge.index')
            ->with('success', "{$done} konten diimpor. Proses indexing berjalan di latar belakang.");

        return $skipped > 0
            ? $redirect->with('warning', "{$skipped} konten dilewati karena belum dipublikasikan atau teksnya terlalu pendek.")
            : $redirect;
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string', function ($attribute, $value, $fail) {
                if (trim(strip_tags($value)) === '') {
                    $fail('Isi teks wajib diisi.');
                }
            }],
            'type' => ['required', Rule::in(['content', 'faq'])],
            'source_url' => ['nullable', 'string', 'max:500'],
        ], [
            'title.required' => 'Judul wajib diisi.',
            'content.required' => 'Isi teks wajib diisi.',
        ]);

        $data['is_active'] = $request->boolean('is_active');
        // Quick reply hanya berlaku untuk FAQ (lihat KnowledgeEntry::scopeQuickReplies).
        $data['is_quick_reply'] = $data['type'] === 'faq' && $request->boolean('is_quick_reply');

        return $data;
    }

    /** Konten resmi yang bisa diimpor, beserta status indeks jika sudah pernah diimpor. */
    private function sourceRows(string $type): Collection
    {
        $rows = match ($type) {
            'article' => Article::query()->where('is_published', true)->latest()->get(),
            'flyer' => Flyer::query()->where('is_published', true)->latest()->get(),
            'learning_material' => LearningMaterial::readySequence(),
        };

        $imported = KnowledgeEntry::query()->where('source_type', $type)->pluck('index_status', 'source_id');

        return $rows->map(fn ($row) => (object) [
            'id' => $row->id,
            'title' => $row->title,
            'updated_at' => $row->updated_at,
            'status' => $imported->get($row->id),
        ]);
    }
}