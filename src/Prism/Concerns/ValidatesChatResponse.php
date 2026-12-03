<?php

namespace mindtwo\LaravelAiSpark\Prism\Concerns;

use mindtwo\LaravelAiSpark\Support\ErrorMessage;
use Prism\Prism\Exceptions\PrismException;

trait ValidatesChatResponse
{
    protected function validateResponse(array $data): void
    {
        if ($data === []) {
            throw PrismException::providerResponseError('Spark Error: Empty response');
        }

        if (isset($data['error'])) {
            throw PrismException::providerResponseError('Spark Error: '.(ErrorMessage::fromData($data) ?? 'Unknown error'));
        }
    }
}
