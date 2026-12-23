<?php

/**
 * exit() - or a fatal error that unwinds the same way, an exhausted memory limit or a GLib critical
 * under gtk4.diagnostics=fatal (ExitTest passes the ini) - inside PHP
 * that GTK called: the process has to end there, with the script's exit code, in either
 * exception mode. Run by ExitTest as `exit.php <where> <how> <mode>`.
 *
 *   where  signal | idle | iteration | nested | nested-after-throw | nested-before-throw | vfunc
 *          | vfunc-after-exit | handler (the exception handler is what ends the script)
 *   how    exit | memory | fatal | critical
 *   mode   log | rethrow
 */

declare(strict_types=1);

use Gtk4\ExceptionMode;
use Gtk4\GApplication;
use Gtk4\GApplicationFlags;
use Gtk4\GLib;
use Gtk4\GMainLoop;
use Gtk4\GSimpleAction;
use Gtk4\Gtk;
use Gtk4\GtkEntry;
use Gtk4\GtkOrientation;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

[$where, $how, $mode] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? ''];

register_shutdown_function(static function (): void {
    echo "shutdown function ran\n";
});
Gtk::set_exception_handler(static function (object $reported) use ($where): void {
    echo 'handler: ', get_parent_class($reported) ?: $reported::class, "\n";
    if ($where === 'handler') {
        echo "ending\n";
        exit(7);
    }
});
if ($mode === 'rethrow') {
    Gtk::set_exception_mode(ExceptionMode::Rethrow);
}

// What is thrown around the exit has a destructor that drives the loop: releasing it runs PHP,
// and that PHP reaches a boundary of its own.
$thrown = static fn(string $message): RuntimeException => new class ($message) extends RuntimeException {
    public function __destruct()
    {
        GLib::main_context_iteration(false);
    }
};

$end = static function () use ($how): never {
    echo "ending\n";
    if ($how === 'memory') {
        ini_set('memory_limit', '8M');
        $tooMuch = str_repeat('x', 64 << 20);
    }
    if ($how === 'fatal') {
        // a compile error does not unwind: the engine jumps straight out of the GLib frames
        eval('function declared_twice() {} function declared_twice() {}');
    }
    if ($how === 'critical') {
        // here, not at the top: a Gtk::init() before would give the one context iteration its source
        if (!Gtk::init()) {
            exit(77);
        }
        new GtkEntry()->get_chars(1, 0);  // GTK refuses end < start: an E_ERROR in fatal mode
    }
    exit(7);
};
// what must not happen any more once the script is ending
$later = static function (): bool {
    echo "A CALLBACK RAN AFTER THE END\n";
    return false;
};

switch ($where) {
    case 'signal':
        $app = new GApplication('org.phpgtk4.tests.exit.p' . getmypid(), GApplicationFlags::NON_UNIQUE);
        $app->connect('activate', $end);
        $app->connect('activate', $later);
        $app->run([]);
        break;
    case 'idle':
        $loop = new GMainLoop();
        GLib::idle_add($end);
        GLib::timeout_add(200, $later);
        $loop->run();
        break;
    case 'fiber':   // in the `finally` of a fiber dropped while a signal handler of it was suspended
        $loop = new GMainLoop();
        GLib::idle_add(static function () use ($end): void {
            $action = new GSimpleAction('a');
            $action->connect('activate', static function () use ($end): void {
                try {
                    Fiber::suspend();
                } finally {
                    $end();
                }
            });
            $fiber = new Fiber(static fn() => $action->emit('activate', null));
            $fiber->start();
            unset($fiber);
        });
        GLib::timeout_add(200, $later);
        $loop->run();
        break;
    case 'handler':
        $loop = new GMainLoop();
        GLib::idle_add(static function (): bool {
            throw new RuntimeException('what the handler ends the script for');
        });
        GLib::timeout_add(200, $later);
        $loop->run();
        break;
    case 'iteration':
        GLib::idle_add($end);
        // not one iteration: a source of GTK's own can be ready and run before the idle
        while (GLib::main_context_iteration(false)) {
        }
        break;
    case 'nested':
    case 'nested-after-throw':
    case 'nested-before-throw':
        // An iteration inside a callback of run() is a loop the binding does not know: what ends
        // the script there is parked until the iteration returns to PHP, and handlers keep running.
        $throw = static function () use ($thrown): bool {
            throw $thrown('thrown in the nested loop');
        };
        $loop = new GMainLoop();
        GLib::idle_add(static function () use ($where, $end, $throw): bool {
            foreach (
                match ($where) {
                    'nested' => [$end],
                    'nested-after-throw' => [$throw, $end],
                    default => [$end, $throw],  // nested-before-throw
                } as $callback
            ) {
                GLib::idle_add($callback);
            }
            while (GLib::main_context_iteration(false)) {
                // until both have run
            }
            echo "THE CALLBACK WENT ON\n";
            return false;
        });
        GLib::timeout_add(200, $later);
        $loop->run();
        break;
    case 'vfunc':
        if (!Gtk::init()) {
            exit(77);
        }
        $widget = new class ($end) extends GtkWidget {
            public function __construct(private readonly \Closure $end)
            {
                parent::__construct();
            }

            public function vfunc_measure(GtkOrientation $orientation, int $for_size): array
            {
                ($this->end)();
                return [0, 0, -1, -1];
            }
        };
        $widget->measure(GtkOrientation::Horizontal, -1);
        break;
    case 'vfunc-after-exit':
        // close-request runs its handlers, then the class slot: a slot that throws while the exit
        // is on its way must not replace it
        if (!Gtk::init()) {
            exit(77);
        }
        $window = new class ($thrown) extends GtkWindow {
            /** @param \Closure(string): \RuntimeException $thrown */
            public function __construct(private readonly \Closure $thrown)
            {
                parent::__construct();
            }

            public function vfunc_close_request(): bool
            {
                throw ($this->thrown)('thrown after the exit');
            }
        };
        $window->connect('close-request', $end);
        $window->emit('close-request');
        break;
}
echo "THE SCRIPT WENT ON\n";
