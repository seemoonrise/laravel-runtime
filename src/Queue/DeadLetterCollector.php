<?php

// Collects dead letters into the failed-job store (M5-D5). A message that cannot be recorded or deleted is reported (by its message id and the exception's class only: a store's error holds the body) and left for the next collection (SQS keeps it hidden meanwhile), and that queue's collection stops there: for every SQS queue the environment consumes (MOONRISE_QUEUE_INVENTORY, so a draining queue's dead letters are never hidden), it receives from that queue's DLQ ("<physical>-dlq"), records each message through the generation-aware store, and only then deletes it. A crash in between collects the same uuid again: the store finds its row, and the message goes. Two collectors at once record it once. A body that is not a job is recorded in a quarantine envelope, under a uuid derived from its SQS message id (the same on every collection), and can be forgotten but never retried. It runs inside the environment, under the workload's own role; the control plane never reads or moves messages.

namespace Moonrise\Runtime\Queue;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\SqsQueue;
use RuntimeException;
use Throwable;

final readonly class DeadLetterCollector
{
    private const int MOST_PER_RECEIVE = 10;

    /** @param list<string> $queues the consumed SQS queues' physical names */
    public function __construct(
        private GenerationAwareFailedJobProvider $failer,
        private SqsQueue $sqs,
        private string $connection,
        private array $queues,
        private ExceptionHandler $exceptions,
    ) {}

    /** @return array{collected: int, quarantined: int, failed: int, queues: array<string, int>} */
    public function collect(int $limit): array
    {
        $summary = ['collected' => 0, 'quarantined' => 0, 'failed' => 0, 'queues' => []];

        foreach ($this->queues as $queue) {
            $summary['queues'][$queue] = 0;

            while ($summary['collected'] < $limit) {
                $messages = $this->receive($queue, min(self::MOST_PER_RECEIVE, $limit - $summary['collected']));

                if ($messages === []) {
                    break;
                }

                foreach ($messages as $message) {
                    try {
                        $quarantined = $this->record($queue, $message);
                    } catch (Throwable $failure) {
                        $this->exceptions->report(new RuntimeException('Moonrise: collecting dead letter ['.($message['MessageId'] ?? '').'] from ['.$queue.'-dlq] failed with '.$failure::class.'; it stays in the DLQ.'));
                        $summary['failed']++;

                        continue 3;
                    }

                    $summary['collected']++;
                    $summary['quarantined'] += $quarantined ? 1 : 0;
                    $summary['queues'][$queue]++;
                }
            }
        }

        return $summary;
    }

    /** @return list<array<string, mixed>> */
    private function receive(string $queue, int $most): array
    {
        $result = $this->sqs->getSqs()->receiveMessage([
            'QueueUrl' => $this->sqs->getQueue($queue.'-dlq'),
            'MaxNumberOfMessages' => $most,
            'AttributeNames' => ['ApproximateReceiveCount'],
            'WaitTimeSeconds' => 0,
        ]);

        return array_values((array) ($result->get('Messages') ?? []));
    }

    /**
     * Records the message, then deletes it from the DLQ. Whether it was quarantined.
     *
     * @param  array<string, mixed>  $message
     */
    private function record(string $queue, array $message): bool
    {
        $body = (string) ($message['Body'] ?? '');
        $readable = GenerationAwareFailedJobProvider::uuidOf($body) !== null;
        $receives = (int) ($message['Attributes']['ApproximateReceiveCount'] ?? 0);

        $this->failer->log($this->connection, $queue, $readable ? $body : self::quarantined($message), DeadLettered::afterReceives($receives));
        $this->sqs->getSqs()->deleteMessage(['QueueUrl' => $this->sqs->getQueue($queue.'-dlq'), 'ReceiptHandle' => $message['ReceiptHandle']]);

        return ! $readable;
    }

    /** @param array<string, mixed> $message */
    private static function quarantined(array $message): string
    {
        $messageId = (string) ($message['MessageId'] ?? '');
        $hash = md5('moonrise-dead-letter:'.$messageId);

        return json_encode([
            'uuid' => sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12)),
            FailedJobRetry::QUARANTINE => true,
            'displayName' => 'Unreadable message',
            'messageId' => $messageId,
            'body' => (string) ($message['Body'] ?? ''),
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
