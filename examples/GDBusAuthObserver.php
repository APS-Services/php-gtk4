<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GDBusAuthObserver;
use Gtk4\GDBusConnection;
use Gtk4\GDBusConnectionFlags;
use Gtk4\GError;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCheckButton;
use Gtk4\GtkOrientation;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GDBusAuthObserver - a say in how a connection authenticates.
 *
 * GDBusConnection::new_for_address_sync() opens a connection of its own to a bus or a peer at
 * an address - here the session bus, beside the process's singleton - and asks the observer about
 * every authentication mechanism it would try (allow-mechanism). Untick a mechanism and the
 * client never offers it: untick all three and the bus refuses the connection.
 *
 *   bin/php-gtk4 examples/demo.php GDBusAuthObserver
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GDBusAuthObserver',
    'which authentication mechanisms a connection of its own may use',
    function (GtkWindow $win): GtkWidget {
        $label = Demo::label();
        $address = getenv('DBUS_SESSION_BUS_ADDRESS');
        if (!is_string($address) || $address === '') {
            $label->set_markup('<b>no session bus</b>: DBUS_SESSION_BUS_ADDRESS is not set');
            return $label;
        }
        $box = new GtkBox(GtkOrientation::Vertical, 8);
        $allowed = [];
        foreach (['EXTERNAL', 'DBUS_COOKIE_SHA1', 'ANONYMOUS'] as $mechanism) {
            $check = new GtkCheckButton();
            $check->set_label($mechanism);
            $check->set_active(true);
            $allowed[$mechanism] = $check;
            $box->append($check);
        }
        $connect = GtkButton::new_with_label('Connect');
        $box->append($connect);
        $box->append($label);

        $connect->connect('clicked', function () use ($address, $allowed, $label): void {
            $asked = [];
            $observer = new GDBusAuthObserver();
            $observer->connect('allow-mechanism', function (
                GDBusAuthObserver $o,
                string $mechanism,
            ) use (
                $allowed,
                &$asked,
            ): bool {
                $yes = isset($allowed[$mechanism]) && $allowed[$mechanism]->get_active();
                $asked[] = ($yes ? '✔ ' : '✘ ') . $mechanism;
                return $yes;
            });
            $flags = GDBusConnectionFlags::AUTHENTICATION_CLIENT | GDBusConnectionFlags::MESSAGE_BUS_CONNECTION;
            try {
                // synchronous on purpose: the asynchronous new_for_address() authenticates on a thread
                // of GLib's own, where no PHP handler can run (the handler's answer is false there)
                $own = GDBusConnection::new_for_address_sync($address, $flags, $observer);
            } catch (GError $e) {
                $label->set_markup('asked about: ' . htmlspecialchars(implode(', ', $asked))
                    . "\n<b>refused</b>: " . htmlspecialchars($e->getMessage()));
                Demo::status('no connection was made');
                return;
            }
            $label->set_markup('asked about: ' . htmlspecialchars(implode(', ', $asked))
                . "\nconnected as <b>" . htmlspecialchars((string) $own->get_unique_name()) . '</b>');
            $own->close_sync(null);   // a connection of its own: closing it ends nothing else
            Demo::status('the connection is closed again; the process\'s own bus connection never moved');
        });
        return $box;
    },
);
