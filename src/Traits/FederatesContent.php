<?php

namespace DanielPetrica\LaravelActivityPub\Traits;

use DanielPetrica\LaravelActivityPub\Contracts\FederatableContentContract;
use DanielPetrica\LaravelActivityPub\Services\ActivityPubService;
use Illuminate\Database\Eloquent\Model;

trait FederatesContent
{
    protected bool $activityPubWasFederatableBeforeSave = false;

    protected bool $activityPubWasNewBeforeSave = false;

    public static function bootFederatesContent(): void
    {
        // Capture federatable state BEFORE the save using a PHP property
        // (not setAttribute, which leaks into INSERT/UPDATE queries)
        static::saving(function (Model $model): void {
            if (! ($model instanceof FederatableContentContract)) {
                return;
            }

            // `saving` fires after the new attributes have been applied, so
            // shouldFederate() on the live model describes the *new* state.
            // Evaluate the same method on a clone carrying the persisted
            // attributes to answer "was this federatable before the save?".
            // Without this a draft → published save looked like an update and
            // emitted Update for an object remote servers had never seen,
            // making the published post invisible on the fediverse.
            if ($model->exists) {
                $original = clone $model;
                $original->setRawAttributes($model->getRawOriginal(), sync: true);
                $wasFederatable = $original->shouldFederate();
            } else {
                $wasFederatable = false;
            }

            $model->activityPubWasFederatableBeforeSave = $wasFederatable;
            $model->activityPubWasNewBeforeSave = ! $model->exists;
        });

        static::saved(function (Model $model): void {
            if (! ($model instanceof FederatableContentContract)) {
                return;
            }

            if (! $model->shouldFederate()) {
                return;
            }

            $service = app(ActivityPubService::class);

            // Send Create if:
            // - Model was just created, OR
            // - Model was NOT federatable before this save (draft → published)
            // `wasRecentlyCreated` stays true on an instance after later
            // updates, so use the state captured before this save instead.
            if ($model->activityPubWasNewBeforeSave || ! $model->activityPubWasFederatableBeforeSave) {
                $service->sendCreate(content: $model);
            } else {
                $service->sendUpdate(content: $model);
            }
        });

        static::deleted(function (FederatableContentContract $model): void {
            if (! $model->shouldFederate()) {
                return;
            }

            app(ActivityPubService::class)->sendDelete(
                objectId: $model->getActivityPubId(),
                actor: $model->activityPubActor(),
            );
        });
    }

    public function isActivityPubPinned(): bool
    {
        return false;
    }
}
