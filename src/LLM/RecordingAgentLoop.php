<?php

declare(strict_types=1);

namespace App\LLM;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Service\LLM\LLMAgentLoop;
use Sabatier\Service\LLM\LLMAgentLoopOutcome;
use Sabatier\Service\LLM\LLMAgentSession;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\ReActLLMAgentLoop;

/** Keeps the session of a run within reach, because a run that ends in a program fault throws instead of returning, and what the agent had already said and done is lost with it. */
final class RecordingAgentLoop implements LLMAgentLoop
{
    /** @var ArrayClass<LLMMessage> The history the run accumulated, input included; empty while no run has started. */
    public ArrayClass $messages {
        get => $this->session->messages ?? new ArrayClass();
    }
    private ?LLMAgentSession $session = null;

    /** @param LLMAgentLoop $loop The loop that runs the session. */
    public function __construct(private readonly LLMAgentLoop $loop = new ReActLLMAgentLoop())
    {
    }

    #[Override]
    public function run(LLMAgentSession $session): LLMAgentLoopOutcome
    {
        $this->session = $session;
        return $this->loop->run($session);
    }
}
