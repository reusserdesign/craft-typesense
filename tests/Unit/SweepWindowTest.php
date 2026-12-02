<?php

use reusser\typesense\support\SweepWindow;

it('looks back one hour on the first run', function () {
    expect(SweepWindow::start(null, 100_000))->toBe(100_000 - 3600);
});

it('starts a few minutes before the last run so nothing falls between runs', function () {
    expect(SweepWindow::start(90_000, 100_000))->toBe(90_000 - 300);
});

it('never looks back more than a week', function () {
    expect(SweepWindow::start(1, 2_000_000))->toBe(2_000_000 - 7 * 86400);
});

it('ignores a last run in the future', function () {
    expect(SweepWindow::start(200_000, 100_000))->toBe(100_000 - 3600);
});
