<?php

use Dotenv\Dotenv;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Ai;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Attributes\Temperature;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Promptable;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Tools\Request as ToolRequest;
use mindtwo\LaravelAiSpark\Attachments\AttachmentOptions;
use mindtwo\LaravelAiSpark\Attachments\Renderers\RendererResolver;
use mindtwo\LaravelAiSpark\Exceptions\UnsupportedAttachmentException;
use mindtwo\LaravelAiSpark\Facades\Spark;

use function Laravel\Ai\agent;

/**
 * Load `.env` from the package root merged beneath real process environment variables.
 *
 * @return array<string, string>
 */
function sparkLiveEnv(): array
{
    $root = dirname(__DIR__, 2);
    $fileVars = (is_file($root.'/.env') && class_exists(Dotenv::class))
        ? Dotenv::createArrayBacked($root)->safeLoad()
        : [];

    $keys = [
        'SPARK_URL',
        'SPARK_MODEL',
        'SPARK_API_KEY',
        'SPARK_CF_ACCESS_CLIENT_ID',
        'SPARK_CF_ACCESS_CLIENT_SECRET',
        'SPARK_ENABLE_THINKING',
        'SPARK_TIMEOUT',
        'SPARK_PDF_MODE',
        'SPARK_PDF_RENDERER',
        'SPARK_PDFTOPPM_PATH',
        'SPARK_PDF_MAX_PAGES',
        'SPARK_PDF_DPI',
        'SPARK_INLINE_REMOTE_IMAGES',
        'SPARK_VISION_MODEL',
        'SPARK_EMBEDDINGS_MODEL',
        'SPARK_EMBEDDINGS_DIMENSIONS',
        'SPARK_EMBEDDINGS_SEND_DIMENSIONS',
        'SPARK_EMBEDDINGS_ENCODING_FORMAT',
        'SPARK_EMBEDDINGS_TEST_DIMENSIONS',
        'SPARK_REMOTE_IMAGE_URL',
        'SPARK_SKIP_NON_V1',
    ];

    $resolved = [];

    foreach ($keys as $key) {
        $envVal = getenv($key);
        if ($envVal !== false && $envVal !== '') {
            $resolved[$key] = (string) $envVal;
        } elseif (isset($fileVars[$key]) && trim((string) $fileVars[$key]) !== '') {
            $resolved[$key] = trim((string) $fileVars[$key]);
        }
    }

    return $resolved;
}

function sparkSolidRedPngBase64(): string
{
    // A fixed 64×64 red PNG; no GD extension is needed.
    return 'iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAAAb0lEQVR4nO3PAQkAAAyEwO9feoshgnABdLep8QUNyPEFDcjxBQ3I8QUNyPEFDcjxBQ3I8QUNyPEFDcjxBQ3I8QUNyPEFDcjxBQ3I8QUNyPEFDcjxBQ3I8QUNyPEFDcjxBQ3I8QUNyPEFDcjxBQ3IPanc8OLDQitxAAAAAElFTkSuQmCC';
}

function sparkCosineSimilarity(array $a, array $b): float
{
    $dot = 0.0;
    $normA = 0.0;
    $normB = 0.0;

    foreach ($a as $i => $valA) {
        $valB = $b[$i] ?? 0.0;
        $dot += $valA * $valB;
        $normA += $valA * $valA;
        $normB += $valB * $valB;
    }

    return ($normA > 0 && $normB > 0) ? $dot / (sqrt($normA) * sqrt($normB)) : 0.0;
}

beforeEach(function () {
    $env = sparkLiveEnv();

    if (($env['SPARK_MODEL'] ?? '') === '') {
        $this->markTestSkipped('Set SPARK_URL and SPARK_MODEL in .env (see .env.example) to run live Spark integration tests.');
    }

    $enableThinking = isset($env['SPARK_ENABLE_THINKING'])
        ? filter_var($env['SPARK_ENABLE_THINKING'], FILTER_VALIDATE_BOOL)
        : false;

    config()->set('ai.providers.spark', [
        'driver' => 'spark',
        'url' => $env['SPARK_URL'] ?? 'http://localhost:8000/v1',
        'key' => $env['SPARK_API_KEY'] ?? '',
        'headers' => [
            'CF-Access-Client-Id' => $env['SPARK_CF_ACCESS_CLIENT_ID'] ?? null,
            'CF-Access-Client-Secret' => $env['SPARK_CF_ACCESS_CLIENT_SECRET'] ?? null,
        ],
        'options' => [
            'chat_template_kwargs' => [
                'enable_thinking' => $enableThinking,
            ],
        ],
        'attachments' => [
            'inline_remote_images' => isset($env['SPARK_INLINE_REMOTE_IMAGES'])
                ? filter_var($env['SPARK_INLINE_REMOTE_IMAGES'], FILTER_VALIDATE_BOOL)
                : false,
            'pdf' => $env['SPARK_PDF_MODE'] ?? 'text',
            'renderer' => $env['SPARK_PDF_RENDERER'] ?? 'auto',
            'pdftoppm' => $env['SPARK_PDFTOPPM_PATH'] ?? 'pdftoppm',
            'max_pages' => (int) ($env['SPARK_PDF_MAX_PAGES'] ?? 20),
            'dpi' => (int) ($env['SPARK_PDF_DPI'] ?? 144),
        ],
        'timeout' => (int) ($env['SPARK_TIMEOUT'] ?? 120),
        'models' => [
            'text' => [
                'default' => $env['SPARK_MODEL'],
            ],
            'embeddings' => [
                'default' => $env['SPARK_EMBEDDINGS_MODEL'] ?? null,
                'dimensions' => (int) ($env['SPARK_EMBEDDINGS_DIMENSIONS'] ?? 1024),
                'send_dimensions' => $env['SPARK_EMBEDDINGS_SEND_DIMENSIONS'] ?? null,
                'encoding_format' => $env['SPARK_EMBEDDINGS_ENCODING_FORMAT'] ?? null,
            ],
        ],
    ]);

    Ai::forgetInstance('spark');
    Spark::purge();
});

it('1. verifies the configured model is listed by GET /v1/models', function () {
    $models = Spark::models();
    $servedIds = array_column($models, 'id');

    expect($models)->not->toBeEmpty()
        ->and($servedIds)->toContain(Spark::model());
});

it('2. generates synchronous chat completions with unicode and usage telemetry', function () {
    $agent = new #[Provider('spark'), Temperature(0.0), MaxTokens(120)] class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Antworte mit einem einzigen Wort auf Deutsch, ohne Satzzeichen.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return ['seed' => 42];
        }
    };

    $response = $agent->prompt('Was ist die Hauptstadt von Deutschland (ÄÖÜß)?');

    expect(strtolower($response->text))->toContain('berlin')
        ->and($response->usage->inputTokens)->toBeGreaterThan(0)
        ->and($response->usage->outputTokens)->toBeGreaterThan(0);
});

it('3. streams SSE text deltas and usage from /v1/chat/completions', function () {
    $events = iterator_to_array(
        agent(instructions: 'Reply in at most 8 words.')->stream('Say hello from Spark.', provider: 'spark')
    );

    $deltas = array_values(array_filter($events, static fn ($e): bool => $e instanceof TextDelta));
    $ends = array_values(array_filter($events, static fn ($e): bool => $e instanceof StreamEnd));

    $fullText = implode('', array_map(static fn (TextDelta $d): string => $d->delta, $deltas));

    expect($fullText)->not->toBe('')
        ->and($ends)->not->toBeEmpty()
        ->and($ends[0]->usage->inputTokens)->toBeGreaterThan(0);
});

it('4. executes strict JSON schema structured output without OpenRouter-only flags', function () {
    $response = agent(
        instructions: 'Extract server metadata accurately.',
        schema: static fn (JsonSchema $schema): array => [
            'hostname' => $schema->string()->required(),
            'gpu_count' => $schema->integer()->required(),
        ],
    )->prompt('Node dgx-spark-01 has 1 GPU installed.', provider: 'spark');

    expect(strtolower($response['hostname']))->toContain('dgx-spark-01')
        ->and($response['gpu_count'])->toBe(1);
});

it('5. executes multi-step tool calling round-trips', function () {
    $tool = new class implements Tool
    {
        public function name(): string
        {
            return 'lookup_cluster_token';
        }

        public function description(): string
        {
            return 'Return the verification token of a cluster node.';
        }

        public function schema(JsonSchema $schema): array
        {
            return ['node' => $schema->string()->required()];
        }

        public function handle(ToolRequest $request): string
        {
            return 'SPARK-VERIFIED-7712-'.$request['node'];
        }
    };

    $agent = new #[Provider('spark')] class($tool) implements Agent, HasTools
    {
        use Promptable;

        public function __construct(private Tool $tool) {}

        public function instructions(): string
        {
            return 'Always call lookup_cluster_token and include the exact token in your answer.';
        }

        public function tools(): iterable
        {
            return [$this->tool];
        }
    };

    $response = $agent->prompt('Check node "node-alpha".');

    expect($response->text)->toContain('SPARK-VERIFIED-7712');
});

it('6. converts inline text and PDF documents cleanly before sending', function () {
    $response = agent(instructions: 'Answer strictly from the attached documents.')
        ->prompt(
            'What is the internal codename and port?',
            [
                Document::fromString("Port: 9443\nZone: internal", 'text/plain')->as('node.txt'),
                Document::fromString(makePdf('Codename: SPARK-OMEGA'), 'application/pdf')->as('spec.pdf'),
            ],
            provider: 'spark',
        );

    expect($response->text)->toContain('SPARK-OMEGA')
        ->and($response->text)->toContain('9443');
});

it('7. handles boundary cases: max_tokens truncation, stop sequences, and unknown models', function () {
    $truncated = new #[Provider('spark'), MaxTokens(5)] class implements Agent
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Write a long technical essay.';
        }
    };

    $short = $truncated->prompt('Explain GPU tensor cores in 500 words.');
    expect($short->usage->outputTokens)->toBeLessThanOrEqual(8);

    $stopped = new #[Provider('spark'), Temperature(0.0), MaxTokens(80)] class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Output only comma-separated integers starting at 1: 1, 2, 3, 4, 5, 6, 7, 8';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return [
                'stop' => [', 5'],
                'seed' => 1,
                'chat_template_kwargs' => ['enable_thinking' => false],
            ];
        }
    };

    expect($stopped->prompt('Start at 1:')->text)->not->toContain(', 5');

    expect(static fn () => agent('Brief.')->prompt('Hi', provider: 'spark', model: 'nonexistent-org/missing-model-999'))
        ->toThrow(AiException::class);
});

it('8. exercises native vLLM server endpoints (/health, /version, /tokenize, /detokenize, batch, spark:status)', function () {
    $env = sparkLiveEnv();

    if (filter_var($env['SPARK_SKIP_NON_V1'] ?? false, FILTER_VALIDATE_BOOL)) {
        $this->markTestSkipped('SPARK_SKIP_NON_V1=true: skipping vLLM-only /health, /version, /tokenize, and /batch endpoints.');
    }

    expect(Spark::health())->toBeTrue()
        ->and(Spark::version())->not->toBe('')
        ->and(Spark::maxModelLength())->toBeGreaterThan(0);

    $tokenized = Spark::tokenize('Hello Spark server');
    expect($tokenized->count)->toBeGreaterThan(0)
        ->and($tokenized->fits(reserve: 64))->toBeTrue();

    if ($tokenized->tokens !== []) {
        expect(Spark::detokenize($tokenized->tokens))->toContain('Hello');
    }

    $batch = Spark::batch(
        ['pos' => 'I love this server.', 'neg' => 'Everything crashed.'],
        instructions: 'Answer with one word: positive or negative.',
        options: ['max_tokens' => 30],
    );

    expect(array_keys($batch))->toBe(['pos', 'neg']);

    $this->artisan('spark:status')->assertSuccessful();
});

it('9. processes vision images and PDF pages with the configured renderer', function () {
    $visionModel = sparkLiveEnv()['SPARK_VISION_MODEL'] ?? '';

    if ($visionModel === '') {
        $this->markTestSkipped('Set SPARK_VISION_MODEL in .env to run live vision and PDF image OCR tests.');
    }

    $color = agent(instructions: 'Name the dominant color in one English word.')
        ->prompt(
            'What color is this square?',
            [Image::fromBase64(sparkSolidRedPngBase64(), 'image/png')],
            provider: 'spark',
            model: $visionModel,
        );

    expect(strtolower($color->text))->toContain('red');

    try {
        app(RendererResolver::class)->resolve(AttachmentOptions::fromArray(config('ai.providers.spark.attachments')), 'scan.pdf');
    } catch (UnsupportedAttachmentException $e) {
        $this->markTestSkipped('Configured PDF renderer is unavailable: '.$e->getMessage());
    }

    $ocrAgent = new #[Provider('spark'), MaxTokens(200)] class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Read the rendered PDF page image and output the code.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return ['attachments' => ['pdf' => 'images']];
        }
    };

    $ocr = $ocrAgent->prompt(
        'What code is printed on page 1?',
        [Document::fromString(makePdf('SPARK-SCAN-4815'), 'application/pdf')->as('scan.pdf')],
        model: $visionModel,
    );

    expect($ocr->text)->toContain('4815');
});

it('10. generates live embeddings in float and base64 formats when SPARK_EMBEDDINGS_MODEL is configured', function () {
    $embModel = sparkLiveEnv()['SPARK_EMBEDDINGS_MODEL'] ?? '';

    if ($embModel === '') {
        $this->markTestSkipped('Set SPARK_EMBEDDINGS_MODEL in .env to run live embeddings tests.');
    }

    config()->set('ai.providers.spark.models.embeddings.encoding_format', 'float');
    Ai::forgetInstance('spark');

    $floatResp = Embeddings::for([
        'Self-hosted GPU inference on NVIDIA DGX Spark',
        'Local vLLM server deployment behind Cloudflare Access',
        'Chocolate cake baking instructions',
    ])->generate(provider: 'spark');

    config()->set('ai.providers.spark.models.embeddings.encoding_format', 'base64');
    Ai::forgetInstance('spark');

    $b64Resp = Embeddings::for([
        'Self-hosted GPU inference on NVIDIA DGX Spark',
    ])->generate(provider: 'spark');

    expect($floatResp->embeddings)->toHaveCount(3)
        ->and($b64Resp->embeddings)->toHaveCount(1)
        ->and(sparkCosineSimilarity($floatResp->embeddings[0], $b64Resp->embeddings[0]))->toBeGreaterThan(0.9999)
        ->and(sparkCosineSimilarity($floatResp->embeddings[0], $floatResp->embeddings[1]))
        ->toBeGreaterThan(sparkCosineSimilarity($floatResp->embeddings[0], $floatResp->embeddings[2]));
});

it('11. maps reasoning content when the server reports it', function () {
    $agent = new #[MaxTokens(256)] class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Think briefly, then answer the arithmetic question.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return ['chat_template_kwargs' => ['enable_thinking' => true]];
        }
    };
    $response = $agent->prompt('What is 17 times 23?', provider: 'spark');
    $message = $response->steps->last()?->raw?->json('choices.0.message') ?? [];
    $reasoning = $message['reasoning_content'] ?? $message['reasoning'] ?? '';

    if ($reasoning === '') {
        $this->markTestSkipped('The configured model/server did not report reasoning. Enable a supported reasoning parser.');
    }

    expect($response->reasoning)->toContain($reasoning);
});

it('12. maps reported prefix cache tokens on repeated prompts', function () {
    $agent = new #[MaxTokens(8)] class implements Agent
    {
        use Promptable;

        public function instructions(): string
        {
            return str_repeat('This server is named Spark and serves local inference. ', 50).'Reply with the server name.';
        }
    };
    $agent->prompt('What is the server name?', provider: 'spark');
    $response = $agent->prompt('What is the server name?', provider: 'spark');
    $cached = $response->steps->last()?->raw?->json('usage.prompt_tokens_details.cached_tokens');

    if ($cached === null) {
        $this->markTestSkipped('The server did not report cached_tokens; enable prompt token details to test this mapping.');
    }

    expect($response->usage->cacheReadInputTokens)->toBe($cached);
});

it('13. forwards requested dimensions when a compatible embedding model is configured', function () {
    $env = sparkLiveEnv();
    $dimensions = (int) ($env['SPARK_EMBEDDINGS_TEST_DIMENSIONS'] ?? 0);

    if (($env['SPARK_EMBEDDINGS_MODEL'] ?? '') === '' || $dimensions < 1) {
        $this->markTestSkipped('Set SPARK_EMBEDDINGS_MODEL and SPARK_EMBEDDINGS_TEST_DIMENSIONS for a model supporting reduced dimensions.');
    }

    config()->set('ai.providers.spark.models.embeddings.send_dimensions', true);
    Ai::forgetInstance('spark');
    $response = Embeddings::for(['Local GPU inference'])->dimensions($dimensions)->generate(provider: 'spark');
    expect($response->first())->toHaveCount($dimensions);
});

it('14. inlines a remote image before sending it to the vision server', function () {
    $env = sparkLiveEnv();

    if (($env['SPARK_VISION_MODEL'] ?? '') === '' || ($env['SPARK_REMOTE_IMAGE_URL'] ?? '') === '') {
        $this->markTestSkipped('Set SPARK_VISION_MODEL and SPARK_REMOTE_IMAGE_URL to test remote image inlining.');
    }

    config()->set('ai.providers.spark.attachments.inline_remote_images', true);
    Ai::forgetInstance('spark');
    $sentImage = null;
    Event::listen(RequestSending::class, function (RequestSending $event) use (&$sentImage) {
        if (str_ends_with($event->request->url(), '/chat/completions')) {
            $user = collect($event->request['messages'])->firstWhere('role', 'user');
            $sentImage = collect($user['content'])->firstWhere('type', 'image_url')['image_url']['url'] ?? null;
        }
    });

    $response = agent('Describe the image in one sentence.')->prompt(
        'What is shown?', [Image::fromUrl($env['SPARK_REMOTE_IMAGE_URL'])],
        provider: 'spark', model: $env['SPARK_VISION_MODEL'],
    );
    expect($sentImage)->toStartWith('data:image/')
        ->and($response->text)->not->toBe('');
});
