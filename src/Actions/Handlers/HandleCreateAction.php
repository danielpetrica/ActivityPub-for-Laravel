<?php

namespace DanielPetrica\LaravelActivityPub\Actions\Handlers;

use DanielPetrica\LaravelActivityPub\Enums\ActivityType;
use DanielPetrica\LaravelActivityPub\Helpers\SsrfGuard;
use DanielPetrica\LaravelActivityPub\Models\Actor;
use DanielPetrica\LaravelActivityPub\Models\RemoteActor;
use DanielPetrica\LaravelActivityPub\Services\ActivityDispatcher;
use DanielPetrica\LaravelActivityPub\Services\ActivityPubService;
use DanielPetrica\LaravelActivityPub\Services\RemoteActorResolver;

final class HandleCreateAction implements ActivityHandler
{
    public function __construct(
        private ActivityPubService $activityPubService,
        private RemoteActorResolver $remoteActorResolver,
        private ActivityDispatcher $activityDispatcher,
    ) {}

    public function handles(): string
    {
        return 'Create';
    }

    public function handle(Actor $actor, array $payload): void
    {
        $object = $payload['object'] ?? null;
        if (is_string($object) && SsrfGuard::isSafeUrl(url: $object)) {
            $fetched = $this->remoteActorResolver->fetchActorData(actorUri: $object);
            if ($fetched !== null) {
                $payload['object'] = $fetched;
            }
        }

        $remoteActor = $this->remoteActorResolver->resolveFromPayload(payload: $payload);

        $this->activityPubService->recordActivity(
            localActor: $actor,
            type: ActivityType::Create,
            remoteActor: $remoteActor,
            payload: $payload,
            isIncoming: true,
        );

        // Mastodon forwards replies to a local status to the local author's
        // followers from the author's server (forward_for_reply). Mirror that
        // so followers see the conversation in their timelines.
        if (
            config('activitypub.federation.forward_replies', true)
            && $this->isReplyToLocalObject(payload: $payload, actor: $actor)
        ) {
            $this->activityDispatcher->dispatchPayloadToFollowers(
                localActor: $actor,
                activity: $payload,
                excludeInboxUrls: $this->remoteInboxUrls(remoteActor: $remoteActor),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isReplyToLocalObject(array $payload, Actor $actor): bool
    {
        $object = $payload['object'] ?? null;

        if (! is_array($object)) {
            return false;
        }

        $inReplyTo = $object['inReplyTo'] ?? null;
        $targets = is_array($inReplyTo) ? $inReplyTo : [$inReplyTo];

        foreach ($targets as $target) {
            $url = is_array($target) ? ($target['id'] ?? null) : $target;

            if (is_string($url) && $url !== '' && $this->isLocalObjectUrl(url: $url, actor: $actor)) {
                return true;
            }
        }

        return false;
    }

    private function isLocalObjectUrl(string $url, Actor $actor): bool
    {
        $domain = config('activitypub.domain');
        $localHost = is_string($domain) ? parse_url($domain, PHP_URL_HOST) : null;
        $targetHost = parse_url($url, PHP_URL_HOST);

        if (
            is_string($localHost)
            && is_string($targetHost)
            && strtolower($localHost) === strtolower($targetHost)
        ) {
            return true;
        }

        $actorId = rtrim($actor->getActorId(), '/');

        return $url === $actorId || str_starts_with($url, $actorId.'/');
    }

    /**
     * @return list<string>
     */
    private function remoteInboxUrls(?RemoteActor $remoteActor): array
    {
        if ($remoteActor === null) {
            return [];
        }

        $urls = [];

        foreach ([$remoteActor->shared_inbox_url, $remoteActor->inbox_url] as $url) {
            if (is_string($url) && $url !== '') {
                $urls[] = $url;
            }
        }

        return array_values(array_unique($urls));
    }
}
