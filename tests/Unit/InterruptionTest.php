<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Model\Interruption;
use App\Tests\Support\CoreDataTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\Service\LLM\LLMRunStopReason;

final class InterruptionTest extends CoreDataTestCase
{
    /** Core Data validates the stop reason while building the object, so without a valid default the first interrupted run ended in a server error. */
    #[Test]
    public function aNewInterruptionStartsAsAnIncompleteRun(): void
    {
        $interruption = new Interruption($this->context);
        $this->assertSame(LLMRunStopReason::done, $interruption->stopReason);
        $this->assertNull($interruption->failureReason);
    }

    #[Test]
    #[DataProvider("stopReasons")]
    public function everyStopReasonHasItsNotice(LLMRunStopReason $stopReason): void
    {
        $interruption = new Interruption($this->context);
        $interruption->stopReason = $stopReason;
        $this->assertNotEmpty($interruption->message);
        $dictionary = $interruption->dictionaryRepresentation;
        $this->assertSame($stopReason->value, $dictionary["stopReason"]);
        $this->assertSame($interruption->message, $dictionary["message"]);
    }

    /** @return iterable<string, array{LLMRunStopReason}> */
    public static function stopReasons(): iterable
    {
        foreach (LLMRunStopReason::cases() as $stopReason) {
            yield $stopReason->value => [$stopReason];
        }
    }

    #[Test]
    public function aProviderFailureReportsTheProvidersOwnWords(): void
    {
        $interruption = new Interruption($this->context);
        $interruption->stopReason = LLMRunStopReason::providerFailure;
        $interruption->failureReason = " The LLM provider returned HTTP 401: invalid x-api-key ";
        $this->assertSame("The model provider could not complete the request. The LLM provider returned HTTP 401: invalid x-api-key", $interruption->message);
    }
}
