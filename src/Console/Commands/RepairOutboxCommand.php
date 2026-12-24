<?php

namespace DanielPetrica\LaravelActivityPub\Console\Commands;

use DanielPetrica\LaravelActivityPub\Contracts\ActivityBuilderContract;
use DanielPetrica\LaravelActivityPub\Enums\ActivityType;
use DanielPetrica\LaravelActivityPub\Models\Activity;
use DanielPetrica\LaravelActivityPub\Models\Actor;
use DanielPetrica\LaravelActivityPub\Services\ActivityDispatcher;
use DanielPetrica\LaravelActivityPub\Services\ActivityPubService;
use Illuminate\Console\Command;

/**
 * Repairs outboxes where an object was federated with Update activities only.
 *
 * Older releases decided whether a save was a Create by inspecting the model
 * after the new attributes had been applied. Publishing a draft therefore
 * emitted Update for an object remote servers had never received and the post
 * never appeared on the fediverse. Those Update payloads still carry the full
 * object, so a missing Create can be synthesised from the latest one and
 * delivered to the current followers.
 *
 * The command is idempotent: once a Create exists for the object it is skipped.
 */
final class RepairOutboxCommand extends Command
{
    protected $signature = 'activitypub:repair-outbox
        {--dry-run : List the objects that would be repaired without delivering anything}';

    protected $description = 'Send a missing Create activity for outbound objects that only have Updates.';

    public function handle(
        ActivityBuilderContract $activityBuilder,
        ActivityPubService $activityPubService,
        ActivityDispatcher $activityDispatcher,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $repaired = 0;

        $updates = Activity::query()
            ->where('is_incoming', '=', false)
            ->where('type', '=', ActivityType::Update->value)
            ->whereNotNull('object_id')
            ->orderByDesc('id')
            ->get(['id', 'actor_id', 'object_id']);

        foreach ($updates->groupBy('actor_id') as $actorId => $actorUpdates) {
            $actor = Actor::query()->find($actorId);

            if (! $actor instanceof Actor) {
                continue;
            }

            $actorIdUrl = $actor->getActorId();

            foreach ($actorUpdates->unique('object_id') as $update) {
                $objectId = $update->object_id;

                if (! is_string($objectId) || $objectId === '') {
                    continue;
                }

                $baseQuery = Activity::query()
                    ->where('actor_id', '=', $actor->id)
                    ->where('is_incoming', '=', false)
                    ->where('object_id', '=', $objectId);

                if (
                    (clone $baseQuery)->where('type', '=', ActivityType::Create->value)->exists()
                    || (clone $baseQuery)->where('type', '=', ActivityType::Delete->value)->exists()
                ) {
                    continue;
                }

                $source = Activity::query()->find($update->id);
                $object = $source?->payload['object'] ?? null;

                if (! is_array($object) || ($object['id'] ?? null) !== $objectId) {
                    continue;
                }

                // Actor profile updates are Update(Person) and are not content
                // Creates; wrapping a Person object in Create would confuse
                // remote servers.
                $objectType = $object['type'] ?? null;

                if (
                    $objectId === $actorIdUrl
                    || in_array($objectType, ['Person', 'Group', 'Service', 'Application', 'Organization'], true)
                ) {
                    continue;
                }

                if ($dryRun) {
                    $this->line(string: "Would repair {$objectId}");

                    continue;
                }

                $create = $activityBuilder->buildActivity(
                    type: 'Create',
                    actor: $actor,
                    object: $object,
                );

                $record = $activityPubService->recordActivity(
                    localActor: $actor,
                    type: ActivityType::Create,
                    remoteActor: null,
                    payload: $create,
                );

                $activityDispatcher->dispatchToFollowers(
                    localActor: $actor,
                    activityId: $record->id,
                );

                $repaired++;
                $this->info(string: "Repaired {$objectId} (Activity #{$record->id})");
            }
        }

        if ($dryRun) {
            $this->info(string: 'Dry run complete; no activities were recorded or delivered.');

            return self::SUCCESS;
        }

        $this->info(string: "Repaired {$repaired} object(s) missing a Create activity.");

        return self::SUCCESS;
    }
}
