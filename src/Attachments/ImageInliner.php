<?php

namespace mindtwo\LaravelAiSpark\Attachments;

use Illuminate\Support\Facades\Http;
use mindtwo\LaravelAiSpark\Exceptions\UnsupportedAttachmentException;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Throwable;

/**
 * Optionally downloads external `Image::fromUrl()` links on the Laravel app server and
 * converts them to base64 data URLs when the vLLM server runs on an isolated network
 * without outbound internet egress.
 */
class ImageInliner
{
    /**
     * @param  array<int, Message>  $messages
     */
    public function inlineMessages(array $messages, AttachmentOptions $options = new AttachmentOptions): void
    {
        if (! $options->inlineRemoteImages) {
            return;
        }

        foreach ($messages as $message) {
            if (! $message instanceof UserMessage) {
                continue;
            }

            $parts = [];

            foreach ($message->additionalContent as $part) {
                $parts[] = $part instanceof Image ? $this->inlineImage($part) : $part;
            }

            $message->additionalContent = $parts;
        }
    }

    protected function inlineImage(Image $image): Image
    {
        if (! $image->isUrl()) {
            return $image;
        }

        $url = (string) $image->url();

        if (str_starts_with($url, 'data:')) {
            return $image;
        }

        try {
            $response = Http::timeout(30)->get($url)->throw();
        } catch (Throwable $e) {
            throw UnsupportedAttachmentException::remoteImageDownloadFailed($url, $e->getMessage(), $e);
        }

        $body = $response->body();

        if ($body === '') {
            throw UnsupportedAttachmentException::remoteImageDownloadFailed($url, 'Response body is empty.');
        }

        $mimeType = $this->resolveMimeType(
            $response->header('Content-Type'),
            $url,
            $image->hasMimeType() ? $image->mimeType() : null,
            $body,
        );

        return Image::fromRawContent($body, $mimeType);
    }

    protected function resolveMimeType(?string $contentType, string $url, ?string $fallback, string $body): string
    {
        if ($contentType !== null && $contentType !== '') {
            $clean = strtolower(trim(explode(';', $contentType)[0]));

            if (str_starts_with($clean, 'image/')) {
                return $clean;
            }
        }

        if ($fallback !== null && str_starts_with($fallback, 'image/')) {
            return $fallback;
        }

        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);

        if (is_string($detected) && str_starts_with($detected, 'image/')) {
            return $detected;
        }

        $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return match ($extension) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };
    }
}
