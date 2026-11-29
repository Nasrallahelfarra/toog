<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Gemini API over REST (generateContent). JSON output uses
 * responseMimeType + responseJsonSchema; images come back as inlineData.
 */
class GeminiProvider implements AiProvider
{
    /**
     * @param  array{api_key: string, base_url: string, text_model: string, image_model: string, timeout: int}  $config
     */
    public function __construct(private readonly array $config) {}

    /** Bound this call without changing the shared provider used by other jobs. */
    public function withTimeout(int $seconds): self
    {
        return new self([...$this->config, 'timeout' => max(1, min($this->config['timeout'], $seconds))]);
    }

    public function name(): string
    {
        return 'gemini';
    }

    public function textModel(): string
    {
        return $this->config['text_model'];
    }

    public function imageModel(): string
    {
        return $this->config['image_model'];
    }

    public function json(string $system, string $prompt, array $schema, array $images = []): AiResponse
    {
        $parts = $this->parts($images, $prompt);

        $body = $this->generate($this->textModel(), [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => $schema,
            ],
        ]);

        $text = collect($body['candidates'][0]['content']['parts'] ?? [])
            ->pluck('text')
            ->filter()
            ->implode('');

        $data = json_decode($text, true);

        if (! is_array($data)) {
            throw new AiException('Gemini returned a response that is not valid JSON.');
        }

        [$in, $out] = $this->usage($body);

        return new AiResponse($data, $this->textModel(), $in, $out);
    }

    public function chat(string $system, array $turns, array $schema): AiResponse
    {
        $payload = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => array_map(fn (array $turn) => [
                'role' => $turn['role'] === 'assistant' ? 'model' : 'user',
                'parts' => $this->parts($turn['images'] ?? [], $turn['text']),
            ], $turns),
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => $schema,
            ],
        ];

        // A person is waiting on a chat turn: ask for light thinking (about
        // half the wait, measured 2026-11-29). A model that does not take the
        // setting answers without it.
        $level = $this->config['chat_thinking'] ?? null;
        try {
            $body = $this->generate($this->textModel(), filled($level)
                ? [...$payload, 'generationConfig' => [...$payload['generationConfig'], 'thinkingConfig' => ['thinkingLevel' => $level]]]
                : $payload);
        } catch (AiException $e) {
            if (blank($level) || ! str_contains(strtolower($e->getMessage()), 'thinking')) {
                throw $e;
            }
            $body = $this->generate($this->textModel(), $payload);
        }

        $text = collect($body['candidates'][0]['content']['parts'] ?? [])
            ->pluck('text')
            ->filter()
            ->implode('');

        $data = json_decode($text, true);

        if (! is_array($data)) {
            throw new AiException('Gemini returned a response that is not valid JSON.');
        }

        [$in, $out] = $this->usage($body);

        return new AiResponse($data, $this->textModel(), $in, $out);
    }

    public function image(string $prompt, array $references = [], string $aspectRatio = '1:1'): AiImageResponse
    {
        $parts = $this->parts($references, $prompt);

        $body = $this->generate($this->imageModel(), [
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => [
                'responseModalities' => ['IMAGE'],
                'imageConfig' => ['aspectRatio' => $aspectRatio],
            ],
        ]);

        $inline = collect($body['candidates'][0]['content']['parts'] ?? [])
            ->map(fn (array $part) => $part['inlineData'] ?? $part['inline_data'] ?? null)
            ->filter()
            ->first();

        if (! $inline) {
            $reason = $body['candidates'][0]['finishReason'] ?? $body['promptFeedback']['blockReason'] ?? 'unknown';

            throw new AiException("Gemini returned no image (reason: {$reason}).");
        }

        [$in, $out] = $this->usage($body);

        return new AiImageResponse(
            base64_decode($inline['data']),
            $inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png',
            $this->imageModel(),
            $in,
            $out,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function generate(string $model, array $payload): array
    {
        try {
            return $this->client()
                ->post("models/{$model}:generateContent", $payload)
                ->throw()
                ->json();
        } catch (RequestException $e) {
            $message = $e->response->json('error.message') ?? $e->getMessage();

            throw new AiException("Gemini request failed: {$message}", previous: $e);
        } catch (ConnectionException $e) {
            throw new AiException('Could not reach the Gemini API: '.$e->getMessage(), previous: $e);
        }
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl($this->config['base_url'])
            ->withHeaders(['x-goog-api-key' => $this->config['api_key']])
            ->connectTimeout(min(10, $this->config['timeout']))
            ->timeout($this->config['timeout'])
            ->retry(2, 1500, fn ($e) => $e instanceof RequestException && in_array($e->response->status(), [429, 500, 503], true), throw: false)
            ->acceptJson();
    }

    /**
     * Thinking tokens are billed as output.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: int}
     */
    private function usage(array $body): array
    {
        $usage = $body['usageMetadata'] ?? [];

        return [
            (int) ($usage['promptTokenCount'] ?? 0),
            (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0),
        ];
    }

    /**
     * Each image, introduced by its label when it has one, then the prompt.
     *
     * @param  list<array{mime: string, data: string, label?: string}>  $images
     * @return list<array<string, mixed>>
     */
    private function parts(array $images, string $prompt): array
    {
        $parts = [];

        foreach ($images as $image) {
            if (filled($image['label'] ?? null)) {
                $parts[] = ['text' => $image['label']];
            }
            $parts[] = ['inlineData' => ['mimeType' => $image['mime'], 'data' => $image['data']]];
        }

        $parts[] = ['text' => $prompt];

        return $parts;
    }
}
