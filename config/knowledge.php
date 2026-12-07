<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Chunking
    |--------------------------------------------------------------------------
    |
    | Knowledge base text is split into chunks of at most "size" characters;
    | neighbouring chunks share about "overlap" characters. The overlap must
    | be less than half the size.
    |
    */

    'chunk' => [
        'size' => (int) env('KNOWLEDGE_CHUNK_SIZE', 800),
        'overlap' => (int) env('KNOWLEDGE_CHUNK_OVERLAP', 100),
    ],

    // Content whose plain text is shorter than this is not imported.
    'min_content_length' => (int) env('KNOWLEDGE_MIN_CONTENT_LENGTH', 30),

    /*
    |--------------------------------------------------------------------------
    | Gemini embeddings
    |--------------------------------------------------------------------------
    |
    | Questions must be embedded with the same model and dimensions as the
    | chunks. After changing either one, run "php artisan knowledge:reindex --all".
    |
    */

    'embedding' => [
        'api_key' => env('GEMINI_API_KEY'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'model' => env('GEMINI_EMBEDDING_MODEL', 'gemini-embedding-2'),
        'dimensions' => (int) env('GEMINI_EMBEDDING_DIMENSIONS', 768),
        'timeout' => (int) env('GEMINI_TIMEOUT', 30),
    ],

];
