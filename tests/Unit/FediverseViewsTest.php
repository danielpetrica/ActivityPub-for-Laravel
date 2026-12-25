<?php

it('does not use blade-escaped echoes in the Fediverse views', function (): void {
    $views = glob(__DIR__.'/../../resources/views/fediverse/*.blade.php') ?: [];

    expect($views)->not->toBeEmpty();

    $offenders = [];

    foreach ($views as $view) {
        $contents = file_get_contents($view);

        // `@{{ ... }}` is Blade's "print this expression literally" syntax: the
        // rendered page then shows the raw Blade code instead of the value.
        if (is_string($contents) && str_contains($contents, '@{{')) {
            $offenders[] = basename($view);
        }
    }

    expect($offenders)->toBe([]);
});
