<?php

declare(strict_types=1);

use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\Exception\PublicationException;
use Componenta\CQRS\Queue\ExecutionMode;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\Queue\Console\Command\FailureListCommand;
use Componenta\Queue\Console\Command\FailureRedriveCommand;
use Componenta\Queue\Ecosystem\Tests\BusinessCommand;
use Componenta\Queue\Ecosystem\Tests\EcosystemFixture;
use Componenta\Queue\Exception\IndeterminateOperationException;
use Componenta\Queue\Exception\ReceiverClosedException;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\FailureStatus;
use Componenta\Queue\Message;
use Componenta\Queue\OperationOutcome;
use Componenta\Queue\PublisherInterface;
use Symfony\Component\Console\Tester\CommandTester;

it('composes real App, CQRS, Console and PostgreSQL with scope cleanup before acknowledgment', function (bool $prepared): void {
    $fixture = new EcosystemFixture($prepared);
    try {
        $producer = $fixture->producer();
        $first = $producer->dispatch(new BusinessCommand('first'), ['tenant' => 'alpha']);
        $second = $producer->dispatch(new BusinessCommand('second'), ['tenant' => 'beta']);
        expect($fixture->operations)->toBe([])->and($fixture->resources)->toBe([]);

        $result = $fixture->work(2);
        $expectedEvents = [];
        $executions = [];
        foreach ($fixture->operations as $executed) {
            $tenant = $executed->attributes['tenant'];
            array_push($expectedEvents, 'open:' . $tenant, 'handle:' . $tenant, 'cleanup:' . $tenant);
            $executions[$executed->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID]] = $executed;
        }

        expect($result['status'])->toBe(0)
            ->and($result['report']['processed'])->toBe(2)
            ->and($result['report']['stoppedBecause'])->toBe('message_limit')
            ->and($fixture->openedSessions)->toBe(1)
            ->and($fixture->operations)->toHaveCount(2)
            ->and($fixture->resources[0])->not->toBe($fixture->resources[1])
            ->and(array_column($fixture->resources, 'closed'))->toBe([true, true])
            ->and($fixture->cleanupStates)->toBe(['leased', 'leased'])
            ->and($fixture->events)->toBe($expectedEvents)
            ->and($fixture->countMessages())->toBe(2);
        foreach ([$first, $second] as $original) {
            $executed = $executions[$original->id->toString()];
            expect($executed->id->toString())->not->toBe($original->id->toString())
                ->and($executed->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($original->id->toString())
                ->and($executed->attributes[EnqueueMiddleware::ATTR_EXECUTION_MODE])->toBe(ExecutionMode::SYNC)
                ->and($fixture->ledger($original->id->toString())['state'])->toBe('completed');
        }
        expect(fn () => $fixture->lastReceiver->receive())->toThrow(ReceiverClosedException::class);
    } finally {
        $fixture->close();
    }
})->with(['source' => false, 'prepared' => true]);

it('retains a cleanup failure in PostgreSQL and redrives the same command through console administration', function (): void {
    $fixture = new EcosystemFixture(true);
    try {
        $original = $fixture->producer()->dispatch(new BusinessCommand('sensitive-business-body'), ['tenant' => 'alpha']);
        $fixture->failCleanup = true;
        $first = $fixture->work(1);
        $failure = $fixture->queue->failures()->page(new FailureQuery(1))->items[0];
        $listing = new CommandTester(new FailureListCommand(fn (string $queue) => $fixture->queue->failures()));
        $listStatus = $listing->execute(['queue' => 'business', '--limit' => '1']);

        expect($first['status'])->toBe(0)
            ->and($fixture->ledger($original->id->toString())['state'])->toBe('failed')
            ->and($failure->messageId)->toBe($original->id->toString())
            ->and($failure->status)->toBe(FailureStatus::Pending)
            ->and($listStatus)->toBe(0)
            ->and($listing->getDisplay())->not->toContain('sensitive-business-body');

        $redrive = new CommandTester(new FailureRedriveCommand(fn (string $queue) => $fixture->queue->failures()));
        expect($redrive->execute(['queue' => 'business', 'failure-id' => $failure->failureId]))->toBe(0);
        $fixture->failCleanup = false;
        $second = $fixture->work(1);
        $row = $fixture->ledger($original->id->toString());

        expect($second['status'])->toBe(0)
            ->and($row['state'])->toBe('completed')
            ->and((int) $row['generation'])->toBe(2)
            ->and((int) $row['retry_count'])->toBe(0)
            ->and((int) $row['delivery_count'])->toBe(1)
            ->and($fixture->countMessages())->toBe(1)
            ->and($fixture->operations)->toHaveCount(2)
            ->and($fixture->operations[1]->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($original->id->toString())
            ->and($fixture->queue->failures()->find($failure->failureId)->summary->status)->toBe(FailureStatus::Redriven);
    } finally {
        $fixture->close();
    }
});

it('recovers an unconfirmed CQRS publication with its exact PostgreSQL identity and original delay', function (): void {
    $fixture = new EcosystemFixture();
    try {
        // Deterministic bridge-level fault after real DB commit. The adapter's own
        // suite separately loses actual PostgreSQL COMMIT protocol responses.
        $uncertain = new class ($fixture->queue->publisher()) implements PublisherInterface {
            public function __construct(private PublisherInterface $publisher)
            {
            }
            public function publish(Message $message, int $delayMilliseconds = 0): void
            {
                $this->publisher->publish($message, $delayMilliseconds);
                throw new IndeterminateOperationException('The producer did not receive publication confirmation.');
            }
        };
        $failure = null;
        try {
            $fixture->producer($uncertain)->dispatch(new BusinessCommand('recoverable'), ['tenant' => 'alpha', EnqueueMiddleware::ATTR_DELAY_MILLISECONDS => 25]);
        } catch (PublicationException $error) {
            $failure = $error;
        }
        expect($failure)->toBeInstanceOf(PublicationException::class)
            ->and($failure->outcome)->toBe(OperationOutcome::Indeterminate)
            ->and($failure->delayMilliseconds)->toBe(25)
            ->and($failure->destination)->toBe('business')
            ->and($fixture->countMessages())->toBe(1);

        $fixture->queue->publisher()->publish($failure->originalMessage, $failure->delayMilliseconds);
        $result = $fixture->work(1);

        expect($result['status'])->toBe(0)
            ->and($fixture->countMessages())->toBe(1)
            ->and($fixture->operations)->toHaveCount(1)
            ->and($fixture->operations[0]->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($failure->originalMessage->id)
            ->and($fixture->ledger($failure->originalMessage->id)['state'])->toBe('completed');
    } finally {
        $fixture->close();
    }
});
