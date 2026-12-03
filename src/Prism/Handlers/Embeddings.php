<?php

namespace mindtwo\LaravelAiSpark\Prism\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Prism\Prism\Embeddings\Request;
use Prism\Prism\Embeddings\Response as EmbeddingsResponse;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\Embedding;
use Prism\Prism\ValueObjects\EmbeddingsUsage;
use Prism\Prism\ValueObjects\Meta;

class Embeddings
{
    public function __construct(
        protected PendingRequest $client,
    ) {}

    public function handle(Request $request): EmbeddingsResponse
    {
        $data = $this->sendRequest($request);

        if (! is_array($data['data'] ?? null) || $data['data'] === []) {
            throw PrismException::providerResponseError('Spark Error: Invalid embeddings response');
        }

        foreach ($data['data'] as $item) {
            if (! is_array($item) || ! isset($item['embedding'])) {
                throw PrismException::providerResponseError('Spark Error: Invalid embeddings response');
            }
        }

        return new EmbeddingsResponse(
            embeddings: array_map(
                fn (array $item): Embedding => Embedding::fromArray($this->decodeVector($item['embedding'] ?? [])),
                (array) data_get($data, 'data', []),
            ),
            usage: new EmbeddingsUsage((int) data_get($data, 'usage.total_tokens', 0)),
            meta: new Meta(
                id: (string) data_get($data, 'id', ''),
                model: (string) data_get($data, 'model', $request->model()),
            ),
            raw: $data,
        );
    }

    /**
     * Decode either a standard float array or an IEEE-754 little-endian float32 base64 string (`encoding_format: "base64"`).
     *
     * @return array<int, float>
     */
    protected function decodeVector(mixed $raw): array
    {
        if (is_array($raw)) {
            if ($raw === [] || array_filter($raw, 'is_numeric') !== $raw) {
                throw PrismException::providerResponseError('Spark Error: Invalid embedding vector');
            }

            return array_values(array_map('floatval', $raw));
        }

        if (is_string($raw) && $raw !== '') {
            $binary = base64_decode($raw, true);

            if ($binary === false || $binary === '' || strlen($binary) % 4 !== 0) {
                throw PrismException::providerResponseError('Spark Error: Invalid base64 embedding payload');
            }

            /** @var array<int, float>|false $floats */
            $floats = unpack('g*', $binary);

            return $floats !== false ? array_values($floats) : [];
        }

        throw PrismException::providerResponseError('Spark Error: Invalid embedding vector');
    }

    /**
     * @return array<string, mixed>
     */
    protected function sendRequest(Request $request): array
    {
        /** @var Response $response */
        $response = $this->client->post(
            'embeddings',
            [
                'model' => $request->model(),
                'input' => $request->inputs(),
                ...($request->providerOptions() ?? []),
            ]
        );

        return $response->json() ?? [];
    }
}
