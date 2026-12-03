<?php

use Illuminate\Support\Facades\Http;
use Laravel\Ai\Ai;
use Laravel\Ai\Embeddings;
use mindtwo\LaravelAiSpark\SparkServiceProvider;

it('registers the package config as the default spark connection', function () {
    expect(config('ai.providers.spark'))
        ->driver->toBe('spark')
        ->url->toBe('http://localhost:8000/v1');
});

it('keeps a spark connection defined by the application', function () {
    config()->set('ai.providers.spark', ['driver' => 'spark', 'url' => 'https://app.test/v1']);

    (new SparkServiceProvider(app()))->register();

    expect(config('ai.providers.spark.url'))->toBe('https://app.test/v1');
});

it('fails early when no model is configured', function () {
    config()->set('ai.providers.spark.models.text.default', null);

    Ai::textProvider('spark')->defaultTextModel();
})->throws(LogicException::class, 'No model configured for AI provider [spark]');

it('forwards requested dimensions with the merged package defaults', function () {
    expect(config('ai.providers.spark.models.embeddings.send_dimensions'))->toBeNull();

    config()->set('ai.providers.spark.url', 'https://spark.test/v1');
    config()->set('ai.providers.spark.models.embeddings.default', 'test-embeddings');

    Http::preventStrayRequests();
    Http::fake(['spark.test/v1/embeddings' => Http::response([
        'data' => [['embedding' => [0.1, 0.2]]],
    ])]);

    Embeddings::for(['Hi'])->dimensions(2)->generate(provider: 'spark');

    Http::assertSent(fn ($request) => $request['dimensions'] === 2);
});

it('supports automatic and explicit dimension forwarding modes', function (mixed $mode, int $dimensions, bool $send) {
    config()->set('ai.providers.spark.models.embeddings.send_dimensions', $mode);

    expect(Ai::embeddingProvider('spark')->shouldSendEmbeddingsDimensions($dimensions))->toBe($send);
})->with([
    'auto default' => [null, 1024, false],
    'auto requested' => ['auto', 512, true],
    'always send' => [true, 1024, true],
    'never send' => [false, 512, false],
]);
