<?php

namespace DanielPetrica\LaravelActivityPub\Services;

use DanielPetrica\LaravelActivityPub\Contracts\FederatableContentContract;
use DanielPetrica\LaravelActivityPub\Enums\InteractionStatus;
use DanielPetrica\LaravelActivityPub\Enums\InteractionType;
use DanielPetrica\LaravelActivityPub\Models\Actor;
use DanielPetrica\LaravelActivityPub\Models\Interaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final class ActivityInteractions
{
    // ── Counting ──

    public static function likeCount(Model $model): int
    {
        return self::countForType(model: $model, type: InteractionType::Like);
    }

    public static function boostCount(Model $model): int
    {
        return self::countForType(model: $model, type: InteractionType::Announce);
    }

    public static function bookmarkCount(Model $model): int
    {
        return self::countForType(model: $model, type: InteractionType::Bookmark);
    }

    public static function commentCount(Model $model): int
    {
        return self::countForType(model: $model, type: InteractionType::Comment);
    }

    public static function quoteCount(Model $model): int
    {
        return self::countForType(model: $model, type: InteractionType::Quote);
    }

    // ── Boolean checks ──

    public static function hasLiked(Model $model, Actor $actor): bool
    {
        return self::existsForType(model: $model, actor: $actor, type: InteractionType::Like);
    }

    public static function hasBoosted(Model $model, Actor $actor): bool
    {
        return self::existsForType(model: $model, actor: $actor, type: InteractionType::Announce);
    }

    public static function hasBookmarked(Model $model, Actor $actor): bool
    {
        return self::existsForType(model: $model, actor: $actor, type: InteractionType::Bookmark);
    }

    // ── Mutations ──

    public static function like(Actor $actor, Model $model): Interaction
    {
        return self::createOrReactivate(actor: $actor, model: $model, type: InteractionType::Like);
    }

    public static function unlike(Actor $actor, Model $model): void
    {
        self::deactivate(actor: $actor, model: $model, type: InteractionType::Like);
    }

    public static function boost(Actor $actor, Model $model): Interaction
    {
        return self::createOrReactivate(actor: $actor, model: $model, type: InteractionType::Announce);
    }

    public static function unboost(Actor $actor, Model $model): void
    {
        self::deactivate(actor: $actor, model: $model, type: InteractionType::Announce);
    }

    public static function bookmark(Actor $actor, Model $model): Interaction
    {
        return self::createOrReactivate(actor: $actor, model: $model, type: InteractionType::Bookmark);
    }

    public static function unbookmark(Actor $actor, Model $model): void
    {
        self::deactivate(actor: $actor, model: $model, type: InteractionType::Bookmark);
    }

    // ── Queries ──

    /** @return Collection<int, Actor> */
    public static function likers(Model $model): Collection
    {
        return self::actorsForType(model: $model, type: InteractionType::Like);
    }

    /** @return Collection<int, Actor> */
    public static function boosters(Model $model): Collection
    {
        return self::actorsForType(model: $model, type: InteractionType::Announce);
    }

    /** @return Collection<int, Interaction> */
    public static function bookmarks(Actor $actor): Collection
    {
        return Interaction::query()
            ->active()
            ->ofType(type: InteractionType::Bookmark)
            ->forActor(actorId: $actor->id)
            ->get();
    }

    /** @return Collection<int, Interaction> */
    public static function recentForModel(Model $model, InteractionType $type, int $limit = 20): Collection
    {
        return self::forModelObject(
            query: Interaction::query()->active()->ofType(type: $type),
            model: $model,
        )
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    // ── Private helpers ──

    private static function countForType(Model $model, InteractionType $type): int
    {
        return self::forModelObject(
            query: Interaction::query()->active()->ofType(type: $type),
            model: $model,
        )->count();
    }

    /**
     * Constrain a query to interactions on the given model.
     *
     * Inbound Like/Announce handlers store the target as `remote_url` with the
     * object's ActivityPub IRI because they only receive that URL. For a
     * federatable content model that IRI is derived from the model, so include
     * those rows alongside the polymorphic `(morph class, primary key)` rows.
     */
    /**
     * @param  Builder<Interaction>  $query
     * @return Builder<Interaction>
     */
    private static function forModelObject(Builder $query, Model $model): Builder
    {
        $objectType = $model->getMorphClass();
        $objectId = (string) $model->getKey();
        $activityPubId = $model instanceof FederatableContentContract
            ? $model->getActivityPubId()
            : null;

        return $query->where(function (Builder $query) use ($objectType, $objectId, $activityPubId): void {
            $query->where(function (Builder $query) use ($objectType, $objectId): void {
                $query->where('object_type', '=', $objectType)
                    ->where('object_id', '=', $objectId);
            });

            if (is_string($activityPubId) && $activityPubId !== '') {
                $query->orWhere(function (Builder $query) use ($activityPubId): void {
                    $query->where('object_type', '=', 'remote_url')
                        ->where('object_id', '=', $activityPubId);
                });
            }
        });
    }

    private static function existsForType(Model $model, Actor $actor, InteractionType $type): bool
    {
        return Interaction::query()
            ->active()
            ->ofType(type: $type)
            ->forObject(
                objectType: $model->getMorphClass(),
                objectId: (string) $model->getKey(),
            )
            ->forActor(actorId: $actor->id)
            ->exists();
    }

    private static function createOrReactivate(Actor $actor, Model $model, InteractionType $type): Interaction
    {
        $existing = Interaction::query()
            ->ofType(type: $type)
            ->forObject(
                objectType: $model->getMorphClass(),
                objectId: (string) $model->getKey(),
            )
            ->forActor(actorId: $actor->id)
            ->first();

        if ($existing !== null) {
            $existing->update(['status' => InteractionStatus::Active]);

            return $existing->refresh();
        }

        return Interaction::create([
            'type' => $type,
            'status' => InteractionStatus::Active,
            'actor_id' => $actor->id,
            'object_type' => $model->getMorphClass(),
            'object_id' => (string) $model->getKey(),
        ]);
    }

    private static function deactivate(Actor $actor, Model $model, InteractionType $type): void
    {
        Interaction::query()
            ->active()
            ->ofType(type: $type)
            ->forObject(
                objectType: $model->getMorphClass(),
                objectId: (string) $model->getKey(),
            )
            ->forActor(actorId: $actor->id)
            ->update(['status' => InteractionStatus::Undone]);
    }

    /** @return Collection<int, Actor> */
    private static function actorsForType(Model $model, InteractionType $type): Collection
    {
        return Interaction::query()
            ->active()
            ->ofType(type: $type)
            ->forObject(
                objectType: $model->getMorphClass(),
                objectId: (string) $model->getKey(),
            )
            ->with('actor')
            ->get()
            ->map(fn (Interaction $interaction) => $interaction->actor)
            ->filter()
            ->values();
    }
}
