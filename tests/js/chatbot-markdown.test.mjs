import test from 'node:test';
import assert from 'node:assert/strict';

import { parseMarkdown } from '../../resources/js/chatbot-markdown.js';

test('teks biasa menjadi satu token teks', () => {
    assert.deepEqual(parseMarkdown('Phishing adalah upaya penipuan.'), [
        { type: 'text', value: 'Phishing adalah upaya penipuan.' },
    ]);
});

test('teks kosong menghasilkan daftar token kosong', () => {
    assert.deepEqual(parseMarkdown(''), []);
    assert.deepEqual(parseMarkdown(null), []);
});

test('**tebal** dan __tebal__ menjadi token strong', () => {
    assert.deepEqual(parseMarkdown('Ini **penting** sekali.'), [
        { type: 'text', value: 'Ini ' },
        { type: 'strong', value: 'penting' },
        { type: 'text', value: ' sekali.' },
    ]);

    assert.deepEqual(parseMarkdown('Ini __penting__ sekali.'), [
        { type: 'text', value: 'Ini ' },
        { type: 'strong', value: 'penting' },
        { type: 'text', value: ' sekali.' },
    ]);
});

test('*miring* dan _miring_ menjadi token em', () => {
    assert.deepEqual(parseMarkdown('File *stealer* berbahaya.'), [
        { type: 'text', value: 'File ' },
        { type: 'em', value: 'stealer' },
        { type: 'text', value: ' berbahaya.' },
    ]);

    assert.deepEqual(parseMarkdown('File _stealer_ berbahaya.'), [
        { type: 'text', value: 'File ' },
        { type: 'em', value: 'stealer' },
        { type: 'text', value: ' berbahaya.' },
    ]);
});

test('baris daftar - dan * diubah menjadi butir dengan indentasi dipertahankan', () => {
    const tokens = parseMarkdown('Langkah:\n- Jangan klik tautan\n* Laporkan\n  - Cek rekening');

    assert.deepEqual(tokens, [
        {
            type: 'text',
            value: 'Langkah:\n• Jangan klik tautan\n• Laporkan\n  • Cek rekening',
        },
    ]);
});

test('tanda bintang tanpa pasangan tetap tampil literal', () => {
    assert.deepEqual(parseMarkdown('Harga 2 * 3 = 6'), [
        { type: 'text', value: 'Harga 2 * 3 = 6' },
    ]);

    assert.deepEqual(parseMarkdown('Satu bintang * saja'), [
        { type: 'text', value: 'Satu bintang * saja' },
    ]);

    assert.deepEqual(parseMarkdown('**belum ditutup'), [
        { type: 'text', value: '**belum ditutup' },
    ]);
});

test('underscore di dalam snake_case tidak dianggap italic', () => {
    assert.deepEqual(parseMarkdown('Nama fungsi ini adalah_knowledge_chunk atau snake_case_name.'), [
        { type: 'text', value: 'Nama fungsi ini adalah_knowledge_chunk atau snake_case_name.' },
    ]);
});

test('tag HTML tetap menjadi teks biasa, bukan markup', () => {
    assert.deepEqual(parseMarkdown('<img src=x onerror=alert(1)> **aman**'), [
        { type: 'text', value: '<img src=x onerror=alert(1)> ' },
        { type: 'strong', value: 'aman' },
    ]);
});

test('baris baru dipertahankan dan CRLF dinormalisasi', () => {
    assert.deepEqual(parseMarkdown('Baris satu\r\nBaris **dua**'), [
        { type: 'text', value: 'Baris satu\nBaris ' },
        { type: 'strong', value: 'dua' },
    ]);
});

test('gabungan bold, italic, dan butir dalam satu jawaban', () => {
    const tokens = parseMarkdown('**Malware** adalah *perangkat lunak* berbahaya.\n- Unduh dari sumber resmi\n- Gunakan **antivirus**');

    assert.deepEqual(tokens, [
        { type: 'strong', value: 'Malware' },
        { type: 'text', value: ' adalah ' },
        { type: 'em', value: 'perangkat lunak' },
        { type: 'text', value: ' berbahaya.\n• Unduh dari sumber resmi\n• Gunakan ' },
        { type: 'strong', value: 'antivirus' },
    ]);
});
