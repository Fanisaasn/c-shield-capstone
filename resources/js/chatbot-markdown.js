/*
 * Parser Markdown-lite untuk jawaban chatbot.
 *
 * Hanya mendukung subset aman yang dipakai model:
 *   - **tebal** / __tebal__
 *   - *miring* / _miring_
 *   - baris daftar "- " / "* " menjadi butir "• "
 *
 * Fungsi ini murni mengembalikan token { type, value }; TIDAK menyentuh DOM
 * dan TIDAK menghasilkan HTML. Renderer di chatbot.js menyusun node teks
 * lewat textContent sehingga tetap aman dari XSS.
 *
 * @param {unknown} input
 * @returns {Array<{type: 'text' | 'strong' | 'em', value: string}>}
 */

const BULLET_LINE = /^(\s*)[-*]\s+(.*)$/;

const INLINE_PATTERN = new RegExp(
    [
        // **tebal**
        /\*\*(?=\S)([^*\n]*?\S)\*\*/.source,
        // __tebal__ (hanya di batas kata agar snake_case aman)
        /(?<![\p{L}\p{N}_])__(?=\S)([^_\n]*?\S)__(?![\p{L}\p{N}_])/u.source,
        // *miring*
        /\*(?=\S)([^*\n]*?\S)\*/.source,
        // _miring_ (hanya di batas kata agar snake_case aman)
        /(?<![\p{L}\p{N}_])_(?=\S)([^_\n]*?\S)_(?![\p{L}\p{N}_])/u.source,
    ].join('|'),
    'gu',
);

export function parseMarkdown(input) {
    const text = String(input ?? '')
        .replace(/\r\n?/g, '\n')
        .split('\n')
        .map((line) => line.replace(BULLET_LINE, '$1• $2'))
        .join('\n');

    const tokens = [];
    let cursor = 0;

    for (const match of text.matchAll(INLINE_PATTERN)) {
        if (match.index > cursor) {
            tokens.push({ type: 'text', value: text.slice(cursor, match.index) });
        }

        if (match[1] !== undefined || match[2] !== undefined) {
            tokens.push({ type: 'strong', value: match[1] ?? match[2] });
        } else {
            tokens.push({ type: 'em', value: match[3] ?? match[4] });
        }

        cursor = match.index + match[0].length;
    }

    if (cursor < text.length) {
        tokens.push({ type: 'text', value: text.slice(cursor) });
    }

    return tokens;
}
