<?php

namespace mindtwo\LaravelAiSpark\Prism;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use mindtwo\LaravelAiSpark\Attachments\AttachmentOptions;
use mindtwo\LaravelAiSpark\Attachments\DocumentConverter;
use mindtwo\LaravelAiSpark\Attachments\ImageInliner;
use mindtwo\LaravelAiSpark\Concerns\FailsOnRedirect;
use mindtwo\LaravelAiSpark\Prism\Handlers\Embeddings;
use mindtwo\LaravelAiSpark\Prism\Handlers\Stream;
use mindtwo\LaravelAiSpark\Prism\Handlers\Structured;
use mindtwo\LaravelAiSpark\Prism\Handlers\Text;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Embeddings\Request as EmbeddingsRequest;
use Prism\Prism\Embeddings\Response as EmbeddingsResponse;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismRequestTooLargeException;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;

/**
 * Prism provider for an OpenAI-compatible vLLM server (`/v1/chat/completions`).
 *
 * Reuses Prism's OpenRouter handlers because they speak plain Chat Completions and
 * forward provider options into the request body, which vLLM needs for extras such
 * as `chat_template_kwargs`. Prism's OpenAI provider is not used because it targets
 * the Responses API.
 */
class Spark extends Provider
{
    use FailsOnRedirect;
    use InitializesClient;

    /**
     * @param  array<string, string>  $headers  Extra headers on every request, e.g. Cloudflare Access service token headers.
     * @param  array<string, mixed>  $defaultOptions  Request body defaults, overridden by an agent's provider options.
     */
    public function __construct(
        #[\SensitiveParameter] public readonly string $apiKey,
        public readonly string $url,
        #[\SensitiveParameter] public readonly array $headers = [],
        public readonly array $defaultOptions = [],
        public readonly AttachmentOptions $attachments = new AttachmentOptions,
        protected DocumentConverter $documents = new DocumentConverter,
        protected ImageInliner $images = new ImageInliner,
    ) {}

    #[\Override]
    public function text(TextRequest $request): TextResponse
    {
        $this->prepare($request);

        return (new Text($this->client($request->clientOptions(), $request->clientRetry())))->handle($request);
    }

    #[\Override]
    public function structured(StructuredRequest $request): StructuredResponse
    {
        $this->prepare($request);

        return (new Structured($this->client($request->clientOptions(), $request->clientRetry())))->handle($request);
    }

    #[\Override]
    public function stream(TextRequest $request): Generator
    {
        $this->prepare($request);

        return (new Stream($this->client($request->clientOptions(), $request->clientRetry())))->handle($request);
    }

    #[\Override]
    public function embeddings(EmbeddingsRequest $request): EmbeddingsResponse
    {
        return (new Embeddings($this->client($request->clientOptions(), $request->clientRetry())))->handle($request);
    }

    public function handleRequestException(string $model, RequestException $e): never
    {
        $status = $e->response->getStatusCode();
        $message = $this->extractErrorMessage($e->response);

        if ($status === 429) {
            $retryAfter = $e->response->header('Retry-After');

            throw PrismRateLimitedException::make(
                rateLimits: [],
                retryAfter: $retryAfter !== '' ? (int) $retryAfter : null,
            );
        }

        match ($status) {
            401 => throw PrismException::providerResponseError(
                sprintf('Spark rejected the API key (401): %s', $message)
            ),
            403 => throw PrismException::providerResponseError(
                sprintf(
                    'Spark access denied (403): %s. Check the Cloudflare Access service token and that the request comes from an allowed network.',
                    $message,
                )
            ),
            400, 404, 422 => throw PrismException::providerResponseError(
                sprintf('Spark rejected the request for model [%s] (%d): %s', $model, $status, $message)
            ),
            413 => throw PrismRequestTooLargeException::make('Spark'),
            502, 503, 504 => throw PrismProviderOverloadedException::make('Spark'),
            default => throw PrismException::providerRequestError($model, $e),
        };
    }

    /**
     * Convert documents (and optionally remote image URLs) into parts vLLM accepts and apply body defaults.
     *
     * An agent may override the attachment settings with an `attachments` provider option.
     * It is consumed here and removed, because vLLM does not know the field.
     */
    protected function prepare(TextRequest|StructuredRequest $request): void
    {
        $providerOptions = $request->providerOptions() ?? [];
        $overrides = $providerOptions['attachments'] ?? [];
        unset($providerOptions['attachments']);
        $request->withProviderOptions($providerOptions);

        $attachmentOptions = $this->attachments->merge(
            is_array($overrides) ? $overrides : ['pdf' => $overrides]
        );

        $this->images->inlineMessages($request->messages(), $attachmentOptions);
        $this->documents->convertMessages($request->messages(), $attachmentOptions);

        $this->applyDefaultOptions($request);
    }

    /**
     * Merge the configured body defaults beneath the request's own provider options.
     */
    protected function applyDefaultOptions(TextRequest|StructuredRequest $request): void
    {
        if ($this->defaultOptions === []) {
            return;
        }

        $request->withProviderOptions(array_replace_recursive(
            $this->defaultOptions,
            $request->providerOptions() ?? [],
        ));
    }

    protected function extractErrorMessage(Response $response): string
    {
        $json = $response->json();

        if (is_array($json)) {
            $message = data_get($json, 'error.message') ?? data_get($json, 'message') ?? data_get($json, 'detail');

            if (is_array($message)) {
                return implode(', ', array_map('strval', $message));
            }

            if (is_string($message) && trim($message) !== '') {
                return trim($message);
            }
        }

        $plain = (string) preg_replace('/<[^>]+>/', ' ', $response->body());
        $plain = trim((string) preg_replace('/\s+/', ' ', $plain));

        if ($plain !== '') {
            return mb_strlen($plain) > 240 ? mb_substr($plain, 0, 240).'...' : $plain;
        }

        return $response->reason() ?: 'Unknown error';
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<mixed>  $retry
     */
    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null): PendingRequest
    {
        return $this->baseClient()
            ->withHeaders($this->headers)
            ->when($this->apiKey, fn (PendingRequest $client) => $client->withToken($this->apiKey))
            ->withOptions(['allow_redirects' => false, ...$options])
            ->withResponseMiddleware($this->failOnRedirect(...))
            ->when($retry !== [], fn (PendingRequest $client) => $client->retry(...$retry))
            ->baseUrl($baseUrl ?? $this->url);
    }
}
