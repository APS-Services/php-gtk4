<?php

declare(strict_types=1);

/*
 * Regression script for GDBusTest::testALastUnrefOnTheWorkerThreadRunsNoPhpCode(). Subscribes
 * and exports on a fresh session-bus connection and drops it, many times: GDBus's worker thread
 * is still handling the AddMatch reply, so it often drops the connection's last reference, and
 * what the module watches the connection with must not run PHP code on that thread (a weak-ref
 * notify did: a segfault on ZTS, 2026-11-24; a PHP signal handler's closure freed its callable
 * there, 2026-12-08), and an export GLib freed must not stay in the teardown list.
 * Must exit 0 and print "dbus ok".
 */

use Gtk4\GBusType;
use Gtk4\GDBusConnection;
use Gtk4\GDBusNodeInfo;
use Gtk4\GLib;

$rounds = (int) ($argv[1] ?? 300);
$info = GDBusNodeInfo::new_for_xml('<node><interface name="org.phpgtk4.LastUnref">'
    . '<method name="Never"/></interface></node>')->interfaces[0];
for ($i = 0; $i < $rounds; $i++) {
    $conn = GDBusConnection::bus_get_sync(GBusType::Session);
    $conn->connect('closed', function (): void {
        // a handler GLib then finalizes on its worker
        echo "never\n";
    });
    $conn->signal_subscribe(null, 'org.phpgtk4.LastUnref', null, null, null, 0, function (): void {
        echo "never\n";
    });
    // a path of its own: the previous round's connection may still be the singleton
    $conn->register_object("/org/phpgtk4/LastUnref/r$i", $info, function (): void {
        echo "never\n";
    });
    // an export without handlers, one left to the connection's end and one unregistered: GLib
    // frees both from an idle, and the request's teardown must not find either afterwards
    $conn->register_object("/org/phpgtk4/LastUnref/n$i", $info, null);
    $conn->unregister_object($conn->register_object("/org/phpgtk4/LastUnref/u$i", $info, null));
    unset($conn);
}
// run the destroy notifies GLib deferred to idles before the request ends
for ($i = 0; $i < 1000 && GLib::main_context_iteration(false); $i++);
echo "dbus ok\n";
