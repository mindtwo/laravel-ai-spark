<?php

namespace mindtwo\LaravelAiSpark\Prism\Handlers;

use Illuminate\Http\Client\Response;
use mindtwo\LaravelAiSpark\Prism\Concerns\BuildsRequestOptions;
use mindtwo\LaravelAiSpark\Prism\Concerns\ExtractsChatUsage;
use mindtwo\LaravelAiSpark\Prism\Concerns\ValidatesChatResponse;
use mindtwo\LaravelAiSpark\Prism\Maps\MessageMap;
use Prism\Prism\Providers\OpenRouter\Handlers\Text as OpenRouterText;
use Prism\Prism\Providers\OpenRouter\Maps\ToolCallMap;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Step;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolResult;

class Text extends OpenRouterText
{
    use BuildsRequestOptions;
    use ExtractsChatUsage;
    use ValidatesChatResponse;

    /**
     * @return array<string, mixed>
     */
    protected function sendRequest(Request $request): array
    {
        /** @var Response $response */
        $response = $this->client->post(
            'chat/completions',
            array_merge([
                'model' => $request->model(),
                'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
            ], $this->buildRequestOptions($request))
        );

        return $response->json() ?? [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, ToolResult>  $toolResults
     */
    protected function addStep(array $data, Request $request, array $toolResults = []): void
    {
        $this->responseBuilder->addStep(new Step(
            text: data_get($data, 'choices.0.message.content') ?? '',
            finishReason: $this->mapFinishReason($data),
            toolCalls: ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls', [])),
            toolResults: $toolResults,
            providerToolCalls: [],
            usage: $this->extractChatUsage($data),
            meta: new Meta(
                id: (string) data_get($data, 'id', ''),
                model: (string) data_get($data, 'model', $request->model()),
            ),
            messages: $request->messages(),
            systemPrompts: $request->systemPrompts(),
            additionalContent: $this->extractChatAdditionalContent($data),
            raw: $data,
        ));
    }
}
