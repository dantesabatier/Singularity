<?php

declare(strict_types=1);

namespace App\LLM;

use Exception;
use Override;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Service\LLM\InProcessLLMToolExecutor;
use Sabatier\Service\LLM\LLMExecutionDeadline;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMToolExecutionResult;
use Sabatier\Service\LLM\LLMToolExecutor;
use Sabatier\Service\MCP\Schema\AttributeSchemaFactory;
use Sabatier\Service\MCP\Schema\ModelDescriptor;
use Sabatier\Service\MCP\Schema\ModelSchemaExtractor;
use Sabatier\Service\MCP\Schema\PredicateGuideFactory;
use Sabatier\Service\MCP\Schema\SchemaLocalizer;
use Sabatier\Service\MCP\Schema\VocabularyRepository;
use Sabatier\Service\MCP\ToolResolver;
use Sabatier\Service\MCP\Tools\ToolRegistry;

/**
 * Runs the Assistant's tools in a context of their own, inside one project.
 *
 * The conversation must not share its context with the tools. A write Core Data refuses, such as an attribute with an invalid name, leaves the refused object inserted in its context, and every save after it fails for the same reason: the agent could not correct the call, and the answer was lost with it. Over `/mcp` each call has a process of its own and the question does not arise; here a context that refused a write is replaced by a new one, which reads the same store.
 */
final class ProjectToolExecutor implements LLMToolExecutor
{
    #[Override]
    public ArrayClass $tools {
        get => $this->executor->tools;
    }
    private ManagedObjectContext $context;
    private InProcessLLMToolExecutor $executor;

    /**
     * @param ManagedObjectContext $conversationContext The context that holds the conversation, whose store and policies the tools share.
     * @param int $projectID The object ID of the project the tools may write.
     */
    public function __construct(private readonly ManagedObjectContext $conversationContext, private readonly int $projectID)
    {
        $this->openContext();
    }

    #[Override]
    public function contains(LLMToolCall $call): bool
    {
        return $this->executor->contains($call);
    }

    #[Override]
    public function isReadOnly(LLMToolCall $call): bool
    {
        return $this->executor->isReadOnly($call);
    }

    #[Override]
    public function isCacheable(LLMToolCall $call): bool
    {
        return $this->executor->isCacheable($call);
    }

    /** @throws Exception */
    #[Override]
    public function execute(LLMToolCall $call, ?LLMExecutionDeadline $deadline = null): LLMToolExecutionResult
    {
        if ($this->isReadOnly($call)) {
            return $this->executor->execute($call, $deadline);
        }
        $refusal = new ProjectWriteScope($this->context, $this->projectID)->refusal($call);
        if ($refusal !== null) {
            return new LLMToolExecutionResult($refusal, true);
        }
        $result = $this->executor->execute($call, $deadline);
        if ($result->isError) {
            $this->openContext();
        }
        return $result;
    }

    private function openContext(): void
    {
        $context = new ManagedObjectContext();
        $context->persistentStoreCoordinator = $this->conversationContext->persistentStoreCoordinator;
        $context->mergePolicy = $this->conversationContext->mergePolicy;
        $context->transactionAuthor = $this->conversationContext->transactionAuthor;
        $descriptor = new ModelDescriptor(new ModelSchemaExtractor($context, new AttributeSchemaFactory()), new VocabularyRepository(), new SchemaLocalizer(), new PredicateGuideFactory());
        $this->context = $context;
        $this->executor = new InProcessLLMToolExecutor(new ToolRegistry(new ToolResolver($context, $descriptor)->resolve()));
    }
}
