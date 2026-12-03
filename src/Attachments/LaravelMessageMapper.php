<?php

namespace mindtwo\LaravelAiSpark\Attachments;

use Illuminate\Http\UploadedFile;
use Laravel\Ai\Files\Audio;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Files\ProviderDocument;
use Laravel\Ai\Files\RemoteImage;
use Laravel\Ai\Files\Video;
use Laravel\Ai\Messages\UserMessage;
use mindtwo\LaravelAiSpark\Exceptions\UnsupportedAttachmentException;
use mindtwo\LaravelAiSpark\Prism\Maps\MessageMap;
use Prism\Prism\ValueObjects\Media\Audio as PrismAudio;
use Prism\Prism\ValueObjects\Media\Document as PrismDocument;
use Prism\Prism\ValueObjects\Media\Image as PrismImage;
use Prism\Prism\ValueObjects\Media\Media;
use Prism\Prism\ValueObjects\Media\Video as PrismVideo;
use Prism\Prism\ValueObjects\Messages\UserMessage as PrismUserMessage;

/**
 * Reuses attachment conversion and ordered content mapping for the native Laravel AI gateway.
 */
class LaravelMessageMapper
{
    public function __construct(protected DocumentConverter $documents, protected ImageInliner $images) {}

    public function map(UserMessage $message, AttachmentOptions $options): array
    {
        $prism = new PrismUserMessage(
            $message->content ?? '',
            $message->attachments->map($this->attachment(...))->all(),
        );

        $this->images->inlineMessages([$prism], $options);
        $this->documents->convertMessages([$prism], $options);

        return (new MessageMap([$prism], []))()[0];
    }

    protected function attachment(File|UploadedFile $file): Media
    {
        if ($file instanceof ProviderDocument) {
            throw UnsupportedAttachmentException::providerFile($file->id);
        }

        if ($file instanceof RemoteImage) {
            return PrismImage::fromUrl($file->url, $file->declaredMimeType());
        }

        if ($file instanceof UploadedFile) {
            return str_starts_with($file->getClientMimeType(), 'image/')
                ? PrismImage::fromRawContent($file->getContent(), $file->getClientMimeType())
                : PrismDocument::fromRawContent($file->getContent(), $file->getClientMimeType(), $file->getClientOriginalName());
        }

        return match (true) {
            $file instanceof Document => PrismDocument::fromRawContent($file->content(), $file->mimeType(), $file->name()),
            $file instanceof Image && method_exists($file, 'content') => PrismImage::fromRawContent($file->content(), $file->mimeType()),
            $file instanceof Audio && method_exists($file, 'content') => PrismAudio::fromRawContent($file->content(), $file->mimeType()),
            $file instanceof Video && method_exists($file, 'content') => PrismVideo::fromRawContent($file->content(), $file->mimeType()),
            default => throw new \InvalidArgumentException('Unsupported attachment type ['.$file::class.']'),
        };
    }
}
