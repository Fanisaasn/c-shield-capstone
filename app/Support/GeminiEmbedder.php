<?php

namespace App\Support;

use App\Exceptions\KnowledgeIndexingException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Turns text into vectors with the Gemini embedContent endpoint.
 *
 * Gemini embeds documents and questions differently, so chunks must go
 * through embedDocument() and user questions through embedQuery().
 */
class GeminiEmbedder
{
    public function model(): string
    {
        return config('knowledge.embedding.model');
    }

    /**
     * @return array{vector: list<float>, tokens: int|null}
     */
    public function embedDocument(string $text, string $title): array
    {
        return $this->usesTaskType()
            ? $this->request($text, ['taskType' => 'RETRIEVAL_DOCUMENT', 'title' => $title])
            : $this->request("title: {$title} | text: {$text}");
    }

    /**
     * @return array{vector: list<float>, tokens: int|null}
     */
    public function embedQuery(string $question): array
    {
        return $this->usesTaskType()
            ? $this->request($question, ['taskType' => 'RETRIEVAL_QUERY'])
            : $this->request("task: search result | query: {$question}");
    }

    /**
     * gemini-embedding-001 takes the task as a field; newer models read it
     * from the text itself.
     */
    private function usesTaskType(): bool
    {
        return $this->model() === 'gemini-embedding-001';
    }

    private function request(string $text, array $options = []): array
    {
        $config = config('knowledge.embedding');

        if (blank($config['api_key'])) {
            throw new KnowledgeIndexingException('GEMINI_API_KEY belum diisi pada berkas .env.');
        }

        try {
            $response = Http::baseUrl($config['base_url'])
                ->withHeaders(['x-goog-api-key' => $config['api_key']])
                ->timeout($config['timeout'])
                ->acceptJson()
                ->post("models/{$config['model']}:embedContent", [
                    'content' => ['parts' => [['text' => $text]]],
                    'output_dimensionality' => $config['dimensions'],
                    ...$options,
                ]);
        } catch (ConnectionException $e) {
            throw new KnowledgeIndexingException('Gemini API tidak dapat dihubungi atau melebihi batas waktu.', true, $e);
        }

        if ($response->failed()) {
            throw new KnowledgeIndexingException(
                "Gemini API gagal (HTTP {$response->status()}): ".($response->json('error.message') ?? 'tanpa keterangan'),
                $response->serverError() || in_array($response->status(), [408, 429], true),
            );
        }

        $vector = $response->json('embedding.values');

        if (! is_array($vector) || count($vector) !== $config['dimensions']) {
            throw new KnowledgeIndexingException('Respons Gemini API tidak berisi vektor dengan dimensi yang diminta.');
        }

        return ['vector' => $vector, 'tokens' => $response->json('usageMetadata.promptTokenCount')];
    }
}
