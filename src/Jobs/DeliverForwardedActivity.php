<?php

namespace DanielPetrica\LaravelActivityPub\Jobs;

use DanielPetrica\LaravelActivityPub\Models\Actor;
use DanielPetrica\LaravelActivityPub\Services\DeliveryClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Delivers an inbound activity (for example a reply) to a local follower,
 * signed by the local actor whose followers should receive it.
 */
final class DeliverForwardedActivity implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 600];

    public int $timeout = 30;

    /**
     * @param  array<string, mixed>  $activity
     */
    public function __construct(
        public string $inboxUrl,
        public array $activity,
        public int $actorId,
    ) {
        $connection = config('activitypub.queue.connection');

        if ($connection !== null) {
            $this->onConnection($connection);
        }

        $this->onQueue(config('activitypub.queue.queue', 'default'));
    }

    public function handle(DeliveryClient $deliveryClient): void
    {
        $actor = Actor::query()->find($this->actorId);

        if ($actor === null) {
            return;
        }

        $result = $deliveryClient->deliver(
            inboxUrl: $this->inboxUrl,
            activity: $this->activity,
            actor: $actor,
        );

        if ($result === null) {
            Log::warning('DeliverForwardedActivity: refused or failed to encode', [
                'inboxUrl' => $this->inboxUrl,
            ]);

            return;
        }

        $status = $result['status'];

        if ($status >= 200 && $status < 300) {
            Log::debug('DeliverForwardedActivity: delivered', [
                'inboxUrl' => $this->inboxUrl,
            ]);

            return;
        }

        if ($status === 429 || $status >= 500) {
            throw new RuntimeException("Forwarded activity delivery failed with status {$status}");
        }

        Log::warning('DeliverForwardedActivity: permanent failure', [
            'inboxUrl' => $this->inboxUrl,
            'status' => $status,
        ]);
    }
}
