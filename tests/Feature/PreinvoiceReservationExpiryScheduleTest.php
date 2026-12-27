<?php

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

it('schedules the official preinvoice reservation expiry command', function () {
    // On shared hosting this is an in-process callback, not a shell command.
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => $event->description === 'preinvoice-official-reservation-expiry'
            || str_contains((string) $event->command, 'preinvoices:expire-reservations'));

    expect($events)->toHaveCount(1)
        ->and($events->first())->toBeInstanceOf(CallbackEvent::class)
        ->and($events->first()->expression)->toBe('*/5 * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue();

    Artisan::shouldReceive('call')->once()->with('preinvoices:expire-reservations')->andReturn(0);
    $events->first()->run(app());
});
