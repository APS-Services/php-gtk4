<?php

/**
 * A fiber that runs a main loop and suspends in one of its callbacks, resumed from a callback of
 * a loop started later: GLib puts the source it dispatched before back when a dispatch returns,
 * so the later one put back the fiber's source, which was freed by then. The next GTask (any
 * widget's first icon theme lookup) read it and hung or crashed. Run by MainLoopTest; prints the
 * refusal, whether the fiber ended, and `done` once a window was built after it.
 */

declare(strict_types=1);

use Gtk4\GLib;
use Gtk4\GMainLoop;
use Gtk4\Gtk;
use Gtk4\GtkWindow;

if (!Gtk::init()) {
    exit(77);
}

$first = new GMainLoop();
$later = new GMainLoop();
$fiber = new Fiber(static function () use ($first): void {
    GLib::idle_add(static function () use ($first): void {
        try {
            Fiber::suspend();
            echo "SUSPENDED\n";
        } catch (FiberError $e) {
            echo $e::class, ': ', $e->getMessage(), "\n";
            $first->quit();
        }
    });
    $first->run();
});
$fiber->start();
GLib::idle_add(static function () use ($fiber, $first, $later): void {
    $first->quit();
    if ($fiber->isSuspended()) {
        $fiber->resume();
    }
    $later->quit();
});
$later->run();
echo $fiber->isTerminated() ? "the fiber ended\n" : "the fiber did not end\n";
new GtkWindow()->destroy();
echo "done\n";
