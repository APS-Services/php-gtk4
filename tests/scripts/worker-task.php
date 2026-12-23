<?php

declare(strict_types=1);

/**
 * Connects to the session bus asynchronously, 3000 times ten at once. The worker thread that connects
 * drops its reference to the GTask handed to the callback, at times after PHP did: the toggle notify
 * then ran on the worker and touched the module globals, a segfault on ZTS. Which one is last is a
 * race: a sixth of the rounds crashed 7 of 15 runs on a CI runner. A connection that fails ends the
 * process with its error (Rethrow); in the default mode it was only logged, its callback never counted it and
 * the loop waited forever.
 */

use Gtk4\ExceptionMode;
use Gtk4\GAsyncResult;
use Gtk4\GDBusConnection;
use Gtk4\GDBusConnectionFlags;
use Gtk4\GLib;
use Gtk4\Gtk;

Gtk::set_exception_mode(ExceptionMode::Rethrow);
$done = 0;
$connected = static function (?object $source, GAsyncResult $res) use (&$done): void {
    GDBusConnection::new_for_address_finish($res)->close_sync(null);
    $done++;
};
$address = (string) getenv('DBUS_SESSION_BUS_ADDRESS');
for ($started = 10; $started <= 30000; $started += 10) {
    for ($i = 0; $i < 10; $i++) {
        GDBusConnection::new_for_address(
            $address,
            GDBusConnectionFlags::AUTHENTICATION_CLIENT,
            null,
            null,
            $connected,
        );
    }
    while ($done < $started) {
        GLib::main_context_iteration(true);
    }
}
echo "done\n";
