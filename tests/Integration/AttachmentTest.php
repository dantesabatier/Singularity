<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Model\Attachment;
use App\Model\Conversation;
use App\Model\Message;
use App\Tests\Support\SQLCoreDataTestCase;
use Exception;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\Foundation\FileManager;
use Sabatier\Service\LLM\LLMMessageRole;

/** Covers the file behind an image of the Assistant, whose address is stored whole and not relative to the application. */
final class AttachmentTest extends SQLCoreDataTestCase
{
    /** @throws Exception */
    #[Test]
    public function aStoredImageIsShownAndSentAgain(): void
    {
        $attachment = $this->makeStoredAttachment();
        $this->assertSame("data:image/png;base64,QUJD", $attachment->dataURL);
        $this->assertSame("QUJD", $attachment->message?->LLMMessage->images?->first["data"]);
    }

    /** @throws Exception */
    #[Test]
    public function deletingTheImageDeletesItsFile(): void
    {
        $attachment = $this->makeStoredAttachment();
        $path = $attachment->url->path ?? self::fail("Attachment has no file");
        $this->context->delete($attachment);
        $this->context->save();
        $this->assertFalse(FileManager::default()->fileExists($path));
    }

    /**
     * Returns the attachment as another context reads it from the store, which is how a conversation is opened again.
     * @throws Exception
     */
    private function makeStoredAttachment(): Attachment
    {
        $url = $this->temporaryURL("image", "png");
        FileManager::default()->createFile($url->path, "ABC");
        $attachment = new Attachment($this->context);
        $attachment->name = "image.png";
        $attachment->url = $url;
        $message = new Message($this->context);
        $message->role = LLMMessageRole::user;
        $message->content = "look";
        $message->addAttachmentsObject($attachment);
        $conversation = new Conversation($this->context);
        $conversation->title = "Images";
        $conversation->provider = "anthropic";
        $conversation->addMessagesObject($message);
        $this->makeProject()->addConversationsObject($conversation);
        $this->context->save();
        $this->context = $this->makeContext();
        return $this->context->fetch(Attachment::fetchRequest())->first ?? self::fail("Attachment was not stored");
    }
}
