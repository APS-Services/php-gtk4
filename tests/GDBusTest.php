<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\ExceptionMode;
use Gtk4\GAsyncResult;
use Gtk4\GBusType;
use Gtk4\GDBusAuthObserver;
use Gtk4\GDBusConnection;
use Gtk4\GDBusConnectionFlags;
use Gtk4\GDBusMethodInvocation;
use Gtk4\GDBusNodeInfo;
use Gtk4\GDBusProxy;
use Gtk4\GDBusProxyFlags;
use Gtk4\GError;
use Gtk4\GLib;
use Gtk4\Gtk;
use Gtk4\GVariant;
use PhpGtk4\Tests\Subclass\PhpActionGroup;

/**
 * D-Bus on the session bus (a private one under tests/run.sh): the connection, an exported
 * object, a proxy, signals and the typed conversions are driven against it.
 *
 * A synchronous call cannot reach an object this same process exports - the main loop that
 * would dispatch it is the one blocked in the call - so every call to our own object is
 * asynchronous and waited for. Calls to the bus daemon itself are synchronous: it answers
 * from another process.
 */
final class GDBusTest extends GtkTestCase
{
    private const IFACE = 'org.phpgtk4.Test';
    private const PATH = '/org/phpgtk4/Test';
    private const PROPS = 'org.freedesktop.DBus.Properties';
    private const XML = '<node><interface name="org.phpgtk4.Test">'
        . '<method name="Echo"><arg type="s" name="text" direction="in"/>'
        . '<arg type="u" name="times" direction="in"/>'
        . '<arg type="s" name="out" direction="out"/><arg type="u" name="count" direction="out"/></method>'
        . '<method name="Fail"/>'
        . '<method name="Layout"><arg type="u" name="revision" direction="out"/>'
        . '<arg type="(ia{sv}av)" name="root" direction="out"/></method>'
        . '<method name="Slow"/>'
        . '<property name="Name" type="s" access="readwrite"/>'
        . '<property name="Path" type="o" access="read"/>'
        . '<property name="Blob" type="ay" access="readwrite"/>'
        . '<signal name="Ping"><arg type="s" name="what"/></signal>'
        . '</interface></node>';

    private static ?GDBusConnection $conn = null;

    /**
     * What the exported object's handlers were asked, in order.
     *
     * @var list<list<mixed>>
     */
    private array $log = [];

    /** The invocation the exported object's `Slow` keeps and never answers. */
    private ?GDBusMethodInvocation $unanswered = null;

    /**
     * The last asynchronous reply: the reply list, or the GError.
     *
     * @var list<mixed>|GError|null
     */
    private array|GError|null $outcome = null;

    /**
     * The session bus - the private one tests/run.sh starts with dbus-run-session, or the
     * environment's. Not a GTestDBus: GTK connects to the session bus at init and GLib keeps
     * that connection as the process singleton, so a bus started here would be bypassed.
     */
    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows') {
            // GLib autolaunches its own minimal session bus there (g_win32_run_session_bus):
            // its ListNames left out our unique name and a signal never came back to its
            // sender (the 2026-09-11 Windows CI run). D-Bus is Linux desktop plumbing.
            self::markTestSkipped('no real session bus on Windows: GLib\'s built-in daemon answers differently');
        }
        if (self::$conn === null) {
            try {
                self::$conn = GDBusConnection::bus_get_sync(GBusType::Session);
            } catch (GError $e) {
                self::markTestSkipped('no session bus: ' . $e->getMessage());
            }
        }
    }

    private static function connection(): GDBusConnection
    {
        self::assertNotNull(self::$conn);
        return self::$conn;
    }

    private static function me(): string
    {
        return (string) self::connection()->get_unique_name();
    }

    /**
     * Run the loop until a reply landed in $outcome, or the budget is spent; returns it. Impure:
     * each call takes the next reply.
     *
     * @return list<mixed>|GError
     * @phpstan-impure
     */
    private function reply(): array|GError
    {
        self::pumpUntil(fn(): bool => $this->outcome !== null);
        self::assertNotNull($this->outcome, 'the D-Bus round trip did not complete in time');
        $outcome = $this->outcome;
        $this->outcome = null;
        return $outcome;
    }

    /** The GAsyncReadyCallback that files the reply (or the error) in $outcome. */
    private function finish(): \Closure
    {
        return function (GDBusConnection|GDBusProxy $source, GAsyncResult $res): void {
            try {
                $reply = $source->call_finish($res);
                self::assertIsList($reply);
                $this->outcome = $reply;
            } catch (GError $e) {
                $this->outcome = $e;
            }
        };
    }

    /**
     * A call to our own object: asynchronous, the reply through finish().
     *
     * @param list<mixed>|null $body
     * @return list<mixed>|GError
     */
    private function callOwn(string $iface, string $method, ?array $body, ?string $signature = null): array|GError
    {
        self::connection(
        )->call(
            self::me(),
            self::PATH,
            $iface,
            $method,
            $body,
            null,
            0,
            -1,
            null,
            $this->finish(),
            $signature,
        );
        return $this->reply();
    }

    /** Export the test object at PATH; the handlers log into $this->log. */
    private function export(): int
    {
        $info = GDBusNodeInfo::new_for_xml(self::XML)->lookup_interface(self::IFACE);
        self::assertNotNull($info);
        $state = ['Name' => 'initial', 'Blob' => []];
        $onCall = function (
            GDBusConnection $c,
            string $sender,
            string $path,
            string $iface,
            string $method,
            array $params,
            GDBusMethodInvocation $inv,
        ): void {
            $this->log[] = [$method, $params, $sender, $path, $iface];
            switch ($method) {
                case 'Echo':
                    [$text, $times] = $params;
                    self::assertIsString($text);
                    self::assertIsInt($times);
                    $inv->return_value([str_repeat($text, $times), $times * 2]);
                    break;
                case 'Fail':
                    $inv->return_dbus_error('org.phpgtk4.Test.Error.Nope', 'no way');
                    break;
                case 'Layout':
                    // dbusmenu's GetLayout: every child is an (ia{sv}av) inside its v, which
                    // only a typed handle can spell - a plain list would cross as an av
                    $child = new GVariant('(ia{sv}av)', [2, ['label' => 'Quit'], []]);
                    $inv->return_value([1, [0, ['children-display' => 'submenu'], [$child]]]);
                    break;
                case 'Slow':
                    // kept and never answered: the caller's timeout is the reply (one it did not
                    // keep would be answered with org.freedesktop.DBus.Error.Failed at once)
                    $this->unanswered = $inv;
                    break;
                default:
                    $inv->return_dbus_error('org.freedesktop.DBus.Error.UnknownMethod', $method);
            }
        };
        $onGet = function (GDBusConnection $c, string $s, string $p, string $i, string $prop) use (&$state): mixed {
            $this->log[] = ['get', $prop];
            return $prop === 'Path' ? '/answered/as/an/object/path' : $state[$prop];
        };
        $onSet = function (
            GDBusConnection $c,
            string $s,
            string $p,
            string $i,
            string $prop,
            mixed $v,
        ) use (
            &$state
        ): bool {
            $this->log[] = ['set', $prop, $v];
            if ($prop === 'Blob' ? !is_array($v) : !is_string($v)) {
                return false;
            }
            $state[$prop] = $v;
            return true;
        };
        return self::connection()->register_object(self::PATH, $info, $onCall, $onGet, $onSet);
    }

    /** @return list<mixed> */
    private function lastLogged(): array
    {
        return $this->log === [] ? [] : $this->log[array_key_last($this->log)];
    }

    /** The exception $fn throws, asserted to be a $class whose message mentions $needle. */
    /**
     * @param class-string<\Throwable> $class
     */
    private function assertThrows(string $class, string $needle, callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e);
            self::assertStringContainsString($needle, $e->getMessage());
            return;
        }
        self::fail("nothing thrown, expected $class");
    }

    public function testTheBusConnectionIsASingletonWithAName(): void
    {
        $conn = self::connection();
        self::assertSame($conn, GDBusConnection::bus_get_sync(GBusType::Session), 'one handle for the singleton');
        self::assertMatchesRegularExpression('/^:\d+\.\d+$/', self::me());
        self::assertFalse($conn->is_closed());
        // the daemon answers a synchronous call from its own process
        $dbus = 'org.freedesktop.DBus';
        $names = $conn->call_sync($dbus, '/org/freedesktop/DBus', $dbus, 'ListNames');
        self::assertIsArray($names[0]);
        self::assertContains(self::me(), $names[0]);
        self::assertSame([], $conn->call_sync($dbus, '/org/freedesktop/DBus', 'org.freedesktop.DBus.Peer', 'Ping'));
    }

    /** The suite's bus address, for a connection of a test's own; skips without one. */
    private static function address(): string
    {
        $address = getenv('DBUS_SESSION_BUS_ADDRESS');
        if (!is_string($address) || $address === '') {
            self::markTestSkipped('DBUS_SESSION_BUS_ADDRESS is not set');
        }
        return $address;
    }

    private const OWN = GDBusConnectionFlags::AUTHENTICATION_CLIENT | GDBusConnectionFlags::MESSAGE_BUS_CONNECTION;

    public function testAConnectionOfItsOwnClosesWithoutEndingTheProcess(): void
    {
        $offered = [];
        $observer = new GDBusAuthObserver();
        $observer->connect('allow-mechanism', function (GDBusAuthObserver $o, string $mechanism) use (&$offered): bool {
            $offered[] = $mechanism;
            return true;
        });
        $own = GDBusConnection::new_for_address_sync(self::address(), self::OWN, $observer);
        self::assertNotSame(self::connection(), $own, 'not the singleton');
        self::assertFalse($own->get_exit_on_close(), 'closing it ends nothing');
        self::assertContains('EXTERNAL', $offered, 'the observer is asked about every mechanism the client offers');
        self::assertTrue($observer->allow_mechanism('EXTERNAL'), 'allow_mechanism() asks the same handler');
        $dbus = 'org.freedesktop.DBus';
        $names = $own->call_sync($dbus, '/org/freedesktop/DBus', $dbus, 'ListNames')[0];
        self::assertIsArray($names);
        self::assertContains($own->get_unique_name(), $names);
        self::assertContains(self::me(), $names, 'one bus, two connections');

        $own->close_sync(null);
        self::pumpUntil(fn(): bool => $own->is_closed());   // GDBus's worker sets the flag just after
        self::assertTrue($own->is_closed());
        self::assertFalse(self::connection()->is_closed(), 'the singleton is untouched');
    }

    public function testAnObserverThatAllowsNoMechanismRefusesTheConnection(): void
    {
        $asked = [];
        $observer = new GDBusAuthObserver();
        $observer->connect('allow-mechanism', function (GDBusAuthObserver $o, string $mechanism) use (&$asked): bool {
            $asked[] = $mechanism;
            return false;
        });
        try {
            GDBusConnection::new_for_address_sync(self::address(), self::OWN, $observer);
            self::fail('a connection no mechanism was allowed for');
        } catch (GError $e) {
            self::assertNotSame([], $asked, 'the refusal came from the observer');
        }
    }

    public function testTheAsynchronousConstructorFinishesWithAConnection(): void
    {
        $made = null;
        GDBusConnection::new_for_address(self::address(), self::OWN, null, null, function (
            ?object $source,
            GAsyncResult $res,
        ) use (&$made): void {
            $made = GDBusConnection::new_for_address_finish($res);
        });
        self::pumpUntil(static function () use (&$made): bool {
            return $made !== null;
        });
        self::assertInstanceOf(GDBusConnection::class, $made);
        self::assertNotSame(self::me(), $made->get_unique_name());
        $made->close_sync(null);
    }

    public function testAnObserverTheWorkerLetsGoOfStaysAlive(): void
    {
        // without a handler GLib allows every mechanism, so authentication succeeds and the worker
        // drops the observer's reference: a toggle notify there touched the module globals off the
        // request thread (a segfault on ZTS); the observer's handle holds a plain reference now
        $observer = new GDBusAuthObserver();
        $made = null;
        GDBusConnection::new_for_address(self::address(), self::OWN, $observer, null, function (
            ?object $source,
            GAsyncResult $res,
        ) use (&$made): void {
            $made = GDBusConnection::new_for_address_finish($res);
        });
        self::pumpUntil(static function () use (&$made): bool {
            return $made !== null;
        });
        self::assertInstanceOf(GDBusConnection::class, $made);
        self::assertTrue($observer->allow_mechanism('EXTERNAL'), 'the handle outlived the worker\'s unref');
        $made->close_sync(null);
    }

    /** A process of its own: without the fix it segfaults on ZTS (see the script). */
    public function testAWorkerMayLetGoOfAnAsyncResultLast(): void
    {
        ob_start();
        new \ReflectionExtension('gtk4')->info();
        if (preg_match('/^glib \(runtime\) => ([\d.]+)$/m', (string) ob_get_clean(), $glib) !== 1) {
            self::fail('phpinfo() does not say which GLib runs');
        }
        if (version_compare($glib[1], '2.90', '>=')) {
            // g_source_unref_internal() on a freed GSource in GDBus's own thread; drop this once fixed there
            self::markTestSkipped("GLib {$glib[1]} crashes on these connections itself, also in plain C");
        }
        self::address();
        exec(sprintf(
            '%s -n -dextension=%s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so')),
            escapeshellarg(__DIR__ . '/scripts/worker-task.php'),
        ), $out, $rc);

        self::assertSame(0, $rc, "exit code $rc:\n" . implode("\n", $out));
        self::assertSame(['done'], $out);
    }

    public function testAHandlerGlibCallsOnAThreadOfItsOwnDoesNotRun(): void
    {
        // the asynchronous constructor authenticates on a GLib worker thread: running the PHP
        // handler there ended the process (a fatal "maximum call stack size" from Zend's stack
        // check on a stack it does not know); the emission sees false instead, which refuses the
        // mechanism, and a warning on stderr says why
        $ran = false;
        $observer = new GDBusAuthObserver();
        $observer->connect('allow-mechanism', function (GDBusAuthObserver $o, string $m) use (&$ran): bool {
            $ran = true;
            return true;
        });
        $outcome = null;
        GDBusConnection::new_for_address(self::address(), self::OWN, $observer, null, function (
            ?object $source,
            GAsyncResult $res,
        ) use (&$outcome): void {
            try {
                $outcome = GDBusConnection::new_for_address_finish($res);
            } catch (GError $e) {
                $outcome = $e;
            }
        });
        self::pumpUntil(static function () use (&$outcome): bool {
            return $outcome !== null;
        });
        self::assertInstanceOf(GError::class, $outcome, 'every mechanism refused: the handler never said yes');
        self::assertFalse($ran, 'PHP ran on a thread that is not the request\'s');
    }

    public function testAProxyRefusesAMethodNameGlibWouldNot(): void
    {
        $dbus = 'org.freedesktop.DBus';
        $flags = GDBusProxyFlags::DO_NOT_LOAD_PROPERTIES;
        $proxy = GDBusProxy::new_sync(self::connection(), $flags, null, $dbus, '/org/freedesktop/DBus', $dbus);
        // 'a.b' is a valid interface name, but GLib splits it into interface 'a', which is not
        foreach (['call', 'call_sync'] as $method) {
            foreach (['not a member', 'a.b', 'org.example.'] as $name) {
                try {
                    $proxy->$method($name);
                    self::fail("$method() passed the invalid name '$name' on");
                } catch (\ValueError $e) {
                    self::assertStringContainsString(
                        'Argument #1 ($method_name) must be a D-Bus member name',
                        $e->getMessage(),
                    );
                }
            }
            try {
                $proxy->$method('Ping', null, 0, -2);
                self::fail("$method() passed a timeout below -1 on");
            } catch (\ValueError $e) {
                self::assertStringContainsString('Argument #4 ($timeout_msec)', $e->getMessage());
            }
        }
        $ping = $proxy->call_sync('org.freedesktop.DBus.Peer.Ping');
        self::assertSame([], $ping, 'interface.member is a name GLib takes');
    }

    public function testATypedProxyCallReachesTheExportedObject(): void
    {
        $id = $this->export();
        self::assertGreaterThan(0, $id);
        try {
            $info = GDBusNodeInfo::new_for_xml(self::XML)->lookup_interface(self::IFACE);
            // DO_NOT_LOAD_PROPERTIES: the constructor would GetAll synchronously from our own
            // object, which this process cannot serve while blocked in the constructor
            $proxy = GDBusProxy::new_sync(
                self::connection(),
                GDBusProxyFlags::DO_NOT_LOAD_PROPERTIES,
                $info,
                self::me(),
                self::PATH,
                self::IFACE,
            );
            self::assertNull($proxy->get_cached_property('Name'));
            self::assertSame(self::IFACE, $proxy->get_interface_info()?->name);

            // the interface info types 3 as the `u` Echo declares, where inference would say `i`
            $proxy->call('Echo', ['ab', 3], 0, -1, null, $this->finish());
            self::assertSame(['ababab', 6], $this->reply());
            self::assertSame(['Echo', ['ab', 3], self::me(), self::PATH, self::IFACE], $this->lastLogged());

            $proxy->call('Fail', null, 0, -1, null, $this->finish());
            $error = $this->reply();
            self::assertInstanceOf(GError::class, $error);
            self::assertStringContainsString('org.phpgtk4.Test.Error.Nope', $error->getMessage());
            self::assertStringContainsString('no way', $error->getMessage());
        } finally {
            self::assertTrue(self::connection()->unregister_object($id));
        }
    }

    public function testAnUntypedCallInfersAndASignatureTypes(): void
    {
        $id = $this->export();
        try {
            // inferred: 2 becomes `i`, Echo wants `u` - the remote side refuses the signature
            $error = $this->callOwn(self::IFACE, 'Echo', ['x', 2]);
            self::assertInstanceOf(GError::class, $error);
            self::assertStringContainsString('(si)', $error->getMessage());

            self::assertSame(['xx', 4], $this->callOwn(self::IFACE, 'Echo', ['x', 2], '(su)'));

            // a reply type that does not match is the transport's error, not a crash
            self::connection(
            )->call(
                self::me(),
                self::PATH,
                self::IFACE,
                'Echo',
                ['x', 1],
                '(i)',
                0,
                -1,
                null,
                $this->finish(),
                '(su)',
            );
            self::assertInstanceOf(GError::class, $this->reply());

            // the unanswered method: the caller's timeout is the reply, and the handler ran
            self::connection(
            )->call(
                self::me(),
                self::PATH,
                self::IFACE,
                'Slow',
                null,
                null,
                0,
                200,
                null,
                $this->finish(),
            );
            $timedOut = $this->reply();
            self::assertInstanceOf(GError::class, $timedOut);
            self::assertStringNotContainsString('org.freedesktop.DBus.Error.Failed', $timedOut->getMessage());
            self::assertSame('Slow', $this->lastLogged()[0]);
            self::assertNotNull($this->unanswered, 'kept, so the timeout and not a Failed reply');
            $this->unanswered->return_value();  // too late for the caller, but not dropped unanswered
        } finally {
            self::assertTrue(self::connection()->unregister_object($id));
        }
    }

    public function testPropertiesGoThroughTheHandlersTypedByTheIntrospection(): void
    {
        $id = $this->export();
        try {
            // Path is declared `o`: the handler's plain string was converted to an object path
            self::assertSame(
                ['/answered/as/an/object/path'],
                $this->callOwn(self::PROPS, 'Get', [self::IFACE, 'Path']),
            );

            self::assertSame([], $this->callOwn(self::PROPS, 'Set', [self::IFACE, 'Name', 'renamed'], '(ssv)'));
            self::assertSame(['set', 'Name', 'renamed'], $this->lastLogged());
            self::assertSame(['renamed'], $this->callOwn(self::PROPS, 'Get', [self::IFACE, 'Name']));

            // a refused set is a D-Bus error to the caller
            self::assertInstanceOf(
                GError::class,
                $this->callOwn(self::PROPS, 'Set', [self::IFACE, 'Name', 7], '(ssv)'),
            );

            $all = [['Name' => 'renamed', 'Path' => '/answered/as/an/object/path', 'Blob' => []]];
            self::assertSame($all, $this->callOwn(self::PROPS, 'GetAll', [self::IFACE]));
        } finally {
            self::assertTrue(self::connection()->unregister_object($id));
        }
    }

    /**
     * GLib's worker thread refs and unrefs the connection for every message it moves. A toggle
     * reference would have GObject call the handle from that thread - a hold or its release on
     * the wrong thread, and a handle PHP had just freed - so the D-Bus classes hold a plain
     * reference (core/object.h, object_threaded_type()). Dropping the last PHP handle while
     * traffic flows is then only an unref; the sanitizer run is what would see anything else.
     */
    public function testDroppingTheConnectionHandleUnderTrafficIsOnlyAnUnref(): void
    {
        $me = self::me();
        self::$conn = null;   // the only PHP reference from here on is the local one
        $dbus = 'org.freedesktop.DBus';
        for ($i = 0; $i < 25; $i++) {
            $conn = GDBusConnection::bus_get_sync(GBusType::Session);
            self::assertSame($me, $conn->get_unique_name(), 'the same connection, a fresh handle');
            $conn->call($dbus, '/org/freedesktop/DBus', 'org.freedesktop.DBus.Peer', 'Ping');
            $conn->emit_signal(null, self::PATH, self::IFACE, 'Ping', ['traffic']);
            unset($conn);   // the worker thread is still moving both messages
            GLib::main_context_iteration(false);
        }
        self::$conn = GDBusConnection::bus_get_sync(GBusType::Session);
        self::assertSame($me, self::$conn->get_unique_name());
    }

    /**
     * A connection the script let go is finalized wherever its last reference goes, and that is
     * often GLib's worker thread (still handling the AddMatch reply of a subscription). What
     * the module watches the connection with must not run PHP code there: a weak-ref notify did,
     * and touched the module globals from a thread without them (a segfault on ZTS, a data race
     * on NTS). Here GTK keeps the session connection alive, so it runs in a fresh process.
     */
    public function testALastUnrefOnTheWorkerThreadRunsNoPhpCode(): void
    {
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        $cmd = sprintf(
            '%s -n -dextension=%s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($so),
            escapeshellarg(__DIR__ . '/scripts/dbus-last-unref.php'),
        );
        $out = [];
        exec($cmd, $out, $rc);
        $output = implode("\n", $out);
        self::assertSame(0, $rc, "exit code $rc:\n$output");
        self::assertSame('dbus ok', $output);
    }

    public function testASignalRoundTrip(): void
    {
        $conn = self::connection();
        $got = null;
        $sub = $conn->signal_subscribe(null, self::IFACE, 'Ping', null, null, 0, function (
            GDBusConnection $c,
            ?string $sender,
            string $path,
            string $iface,
            string $signal,
            array $params,
        ) use (&$got): void {
            $got = [$sender, $path, $iface, $signal, $params];
        });
        self::assertGreaterThan(0, $sub);
        self::assertTrue($conn->emit_signal(null, self::PATH, self::IFACE, 'Ping', ['hello']));
        self::pumpUntil(static function () use (&$got): bool {
            return $got !== null;
        });
        self::assertSame([self::me(), self::PATH, self::IFACE, 'Ping', ['hello']], $got);
        $conn->signal_unsubscribe($sub);
        // the unsubscribe's destroy notify comes from an idle: pump it, nothing may explode
        for ($i = 0; $i < 20; $i++) {
            GLib::main_context_iteration(false);
        }
        $got = 'nothing';
        $conn->emit_signal(null, self::PATH, self::IFACE, 'Ping', ['again']);
        for ($i = 0; $i < 50; $i++) {
            GLib::main_context_iteration(false);
        }
        self::assertSame('nothing', $got, 'unsubscribed');
    }

    public function testAnInvocationAnswersOnce(): void
    {
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $second = null;
        $once = function ($c, $s, $p, $i, $m, $params, GDBusMethodInvocation $inv) use (&$second): void {
            $inv->return_value(['x', 1]);
            try {
                $inv->return_dbus_error('org.x.Y', 'twice');
            } catch (\LogicException $e) {
                $second = $e->getMessage();
            }
        };
        $id = $conn->register_object('/org/phpgtk4/Once', $info, $once);
        try {
            $conn->call(
                self::me(),
                '/org/phpgtk4/Once',
                self::IFACE,
                'Echo',
                ['x', 1],
                null,
                0,
                -1,
                null,
                $this->finish(),
                '(su)',
            );
            self::assertSame(['x', 1], $this->reply());
            self::assertStringContainsString('answered already', (string) $second);
        } finally {
            $conn->unregister_object($id);
        }
    }

    /** A handler that throws before it answers is a Failed reply, not a caller left to time out. */
    public function testAHandlerThatThrowsBeforeItAnswersIsAnErrorReply(): void
    {
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $throws = static function (): void {
            throw new \RuntimeException('the handler gave up');
        };
        $id = $conn->register_object('/org/phpgtk4/Throws', $info, $throws);
        try {
            $reported = $this->captureHandlerException(function () use ($conn): void {
                // the call's own timeout is far beyond what reply() waits
                $conn->call(
                    self::me(),
                    '/org/phpgtk4/Throws',
                    self::IFACE,
                    'Fail',
                    null,
                    null,
                    0,
                    60000,
                    null,
                    $this->finish(),
                );
                $this->outcome = $this->reply();
            });
            self::assertSame('the handler gave up', $reported[0] ?? null, 'the throw was reported');
            $error = $this->outcome;
            self::assertInstanceOf(GError::class, $error);
            self::assertStringContainsString('org.freedesktop.DBus.Error.Failed', $error->getMessage());
            self::assertStringContainsString('the handler of Fail did not answer', $error->getMessage());
        } finally {
            $conn->unregister_object($id);
        }
    }

    /** One that returns without answering and keeps no invocation is a Failed reply and a warning. */
    public function testAHandlerThatReturnsWithoutAnsweringIsAnErrorReply(): void
    {
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        // no return_*(), and the invocation goes with the call
        $id = $conn->register_object('/org/phpgtk4/Forgets', $info, static fn() => null);
        $this->expectsGtkCritical('the handler returned without answering Fail and kept no GDBusMethodInvocation');
        try {
            // the call's own timeout is far beyond what reply() waits
            $conn->call(
                self::me(),
                '/org/phpgtk4/Forgets',
                self::IFACE,
                'Fail',
                null,
                null,
                0,
                60000,
                null,
                $this->finish(),
            );
            $error = $this->reply();
            self::assertInstanceOf(GError::class, $error);
            self::assertStringContainsString('org.freedesktop.DBus.Error.Failed', $error->getMessage());
            self::assertStringContainsString('the handler of Fail did not answer', $error->getMessage());
        } finally {
            $conn->unregister_object($id);
        }
    }

    /** One that kept the invocation and threw got its Failed reply: answering later is refused. */
    public function testAnInvocationKeptByAHandlerThatThrewCountsAsAnswered(): void
    {
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $kept = null;
        $keeps = static function ($c, $s, $p, $i, $m, $params, GDBusMethodInvocation $inv) use (&$kept): void {
            $kept = $inv;
            throw new \RuntimeException('kept it, then gave up');
        };
        $id = $conn->register_object('/org/phpgtk4/Keeps', $info, $keeps);
        try {
            $reported = $this->captureHandlerException(function () use ($conn): void {
                $conn->call(
                    self::me(),
                    '/org/phpgtk4/Keeps',
                    self::IFACE,
                    'Fail',
                    null,
                    null,
                    0,
                    60000,
                    null,
                    $this->finish(),
                );
                $this->outcome = $this->reply();
            });
            self::assertSame('kept it, then gave up', $reported[0] ?? null);
            self::assertInstanceOf(GError::class, $this->outcome);
            self::assertStringContainsString('org.freedesktop.DBus.Error.Failed', $this->outcome->getMessage());
            self::assertInstanceOf(GDBusMethodInvocation::class, $kept);
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('answered already');
            $kept->return_value([]);  // what Fail would answer: refused all the same
        } finally {
            $conn->unregister_object($id);
        }
    }

    /** One that kept the invocation and lets go of it unanswered: the Failed reply comes then. */
    public function testAKeptInvocationDroppedUnansweredIsAnErrorReply(): void
    {
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $kept = null;
        $keeps = static function ($c, $s, $p, $i, $m, $params, GDBusMethodInvocation $inv) use (&$kept): void {
            $kept = $inv;
        };
        $id = $conn->register_object('/org/phpgtk4/Drops', $info, $keeps);
        $this->expectsGtkCritical('the GDBusMethodInvocation of Fail was let go unanswered');
        try {
            $conn->call(
                self::me(),
                '/org/phpgtk4/Drops',
                self::IFACE,
                'Fail',
                null,
                null,
                0,
                60000,
                null,
                $this->finish(),
            );
            self::pumpUntil(static function () use (&$kept): bool {
                return $kept !== null;
            });
            $kept = null;
            $error = $this->reply();
            self::assertInstanceOf(GError::class, $error);
            self::assertStringContainsString('org.freedesktop.DBus.Error.Failed', $error->getMessage());
        } finally {
            $conn->unregister_object($id);
        }
    }

    /** One that kept the invocation gets no Failed reply: its answer later is what the caller sees. */
    public function testAKeptInvocationAnswersLater(): void
    {
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $kept = null;
        $keeps = static function ($c, $s, $p, $i, $m, $params, GDBusMethodInvocation $inv) use (&$kept): void {
            $kept = $inv;
        };
        $id = $conn->register_object('/org/phpgtk4/Later', $info, $keeps);
        try {
            $conn->call(
                self::me(),
                '/org/phpgtk4/Later',
                self::IFACE,
                'Echo',
                ['x', 1],
                null,
                0,
                60000,
                null,
                $this->finish(),
                '(su)',
            );
            self::pumpUntil(static function () use (&$kept): bool {
                return $kept !== null;
            });
            self::assertInstanceOf(GDBusMethodInvocation::class, $kept);
            $kept->return_value(['later', 7]);
            self::assertSame(['later', 7], $this->reply());
        } finally {
            $conn->unregister_object($id);
        }
    }

    /** A GError answer reaches the caller as that error, not as the Failed reply. */
    public function testAHandlerAnsweringWithAGErrorKeepsThatError(): void
    {
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $id = $conn->register_object(
            '/org/phpgtk4/GError',
            $info,
            static function ($c, $s, $p, $i, $m, $params, GDBusMethodInvocation $inv): void {
                $inv->return_gerror(new GError('refused in a GError', 7));
            },
        );
        try {
            $conn->call(
                self::me(),
                '/org/phpgtk4/GError',
                self::IFACE,
                'Fail',
                null,
                null,
                0,
                60000,
                null,
                $this->finish(),
            );
            $error = $this->reply();
            self::assertInstanceOf(GError::class, $error);
            self::assertStringContainsString('refused in a GError', $error->getMessage());
            self::assertStringNotContainsString('org.freedesktop.DBus.Error.Failed', $error->getMessage());
        } finally {
            $conn->unregister_object($id);
        }
    }

    /** A reply its own conversion refuses answers nothing: the throw makes it the Failed reply. */
    public function testAHandlerWhoseReplyIsRefusedIsAnErrorReply(): void
    {
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $id = $conn->register_object(
            '/org/phpgtk4/Refused',
            $info,
            static function ($c, $s, $p, $i, $m, $params, GDBusMethodInvocation $inv): void {
                $inv->return_value(['x']);  // Echo answers (su)
            },
        );
        try {
            $reported = $this->captureHandlerException(function () use ($conn): void {
                $conn->call(
                    self::me(),
                    '/org/phpgtk4/Refused',
                    self::IFACE,
                    'Echo',
                    ['x', 1],
                    null,
                    0,
                    60000,
                    null,
                    $this->finish(),
                    '(su)',
                );
                $this->outcome = $this->reply();
            });
            self::assertNotNull($reported, 'the refused reply was reported');
            self::assertInstanceOf(GError::class, $this->outcome);
            self::assertStringContainsString('org.freedesktop.DBus.Error.Failed', $this->outcome->getMessage());
        } finally {
            $conn->unregister_object($id);
        }
    }

    /** One that answered and then threw keeps its answer: no second reply goes out. */
    public function testAHandlerThatThrowsAfterItAnsweredKeepsItsAnswer(): void
    {
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $answers = static function ($c, $s, $p, $i, $m, $params, GDBusMethodInvocation $inv): void {
            $inv->return_value(['x', 1]);
            throw new \RuntimeException('after the answer');
        };
        $id = $conn->register_object('/org/phpgtk4/Answers', $info, $answers);
        try {
            $reported = $this->captureHandlerException(function () use ($conn): void {
                $conn->call(
                    self::me(),
                    '/org/phpgtk4/Answers',
                    self::IFACE,
                    'Echo',
                    ['x', 1],
                    null,
                    0,
                    -1,
                    null,
                    $this->finish(),
                    '(su)',
                );
                $this->outcome = $this->reply();
            });
            self::assertSame('after the answer', $reported[0] ?? null);
            self::assertSame(['x', 1], $this->outcome);
        } finally {
            $conn->unregister_object($id);
        }
    }

    public function testBodiesMustBeListsAndSignaturesTuples(): void
    {
        $conn = self::connection();
        $dbus = 'org.freedesktop.DBus';
        $ping = fn(
            ?array $body,
            ?string $sig,
        ) => $conn->call_sync(
            $dbus,
            '/',
            $dbus,
            'Ping',
            $body,
            null,
            0,
            -1,
            null,
            $sig,
        );
        $this->assertThrows(\TypeError::class, 'must be a list', fn() => $ping(['a' => 1], null));
        $this->assertThrows(\ValueError::class, 'tuple type', fn() => $ping(['a'], 's'));
        $this->assertThrows(\TypeError::class, '(s)', fn() => $ping(null, '(s)'));
        // GLib reads a type string up to its first NUL: "(s)\0junk" passed as (s)
        $this->assertThrows(\ValueError::class, 'null byte', fn() => $ping(['a'], "(s)\0junk"));
        $reply = fn(string $type) => $conn->call_sync($dbus, '/', $dbus, 'Ping', null, $type, 0, -1, null);
        $this->assertThrows(\ValueError::class, 'null byte', fn() => $reply("()\0junk"));
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $register = fn() => $conn->register_object('not a path', $info, fn() => null);
        $this->assertThrows(\ValueError::class, 'object path', $register);
    }

    /**
     * A `GVariant` handle in a reply or a body keeps the type it spells across the bus: the
     * dbusmenu child arrives as its tuple, and a property set with an `ay` arrives as bytes
     * where the same PHP string would have inferred to `s`.
     */
    public function testAVariantHandleKeepsItsTypeAcrossTheBus(): void
    {
        $id = $this->export();
        try {
            self::assertSame(
                [1, [0, ['children-display' => 'submenu'], [[2, ['label' => 'Quit'], []]]]],
                $this->callOwn(self::IFACE, 'Layout', null),
            );

            // Blob is declared `ay`: GDBus itself checks the value's type before the handler runs
            $bytes = new GVariant('ay', "\x01\x02");
            self::assertSame([], $this->callOwn(self::PROPS, 'Set', [self::IFACE, 'Blob', $bytes], '(ssv)'));
            self::assertSame(['set', 'Blob', [1, 2]], $this->lastLogged(), 'arrived as ay');
            self::assertSame([[1, 2]], $this->callOwn(self::PROPS, 'Get', [self::IFACE, 'Blob']));
            $refused = $this->callOwn(self::PROPS, 'Set', [self::IFACE, 'Blob', "\x01\x02"], '(ssv)');
            self::assertInstanceOf(GError::class, $refused, 'the same PHP string inferred to s');
            self::assertStringContainsString('ay', $refused->getMessage());
            self::assertSame(['get', 'Blob'], $this->lastLogged(), 'GDBus refused it itself, no handler ran');
        } finally {
            self::connection()->unregister_object($id);
        }
    }

    public function testIntrospectionRecordsReadAsProperties(): void
    {
        $node = GDBusNodeInfo::new_for_xml(self::XML);
        self::assertNull($node->path);
        $iface = $node->interfaces[0];
        self::assertSame(self::IFACE, $iface->name);
        self::assertSame(['Echo', 'Fail', 'Layout', 'Slow'], array_map(fn($m) => $m->name, $iface->methods));
        $echo = $iface->lookup_method('Echo');
        self::assertNotNull($echo);
        self::assertSame(['text' => 's', 'times' => 'u'], array_combine(
            array_map(fn($a) => (string) $a->name, $echo->in_args),
            array_map(fn($a) => $a->signature, $echo->in_args),
        ));
        self::assertSame('u', $echo->out_args[1]->signature);
        self::assertSame('Ping', $iface->signals[0]->name);
        self::assertSame('s', $iface->signals[0]->args[0]->signature);
        self::assertSame('Path', $iface->properties[1]->name);
        self::assertSame(1, $iface->properties[1]->flags, 'READABLE');
        self::assertNull($iface->lookup_method('Nope'));
        try {
            GDBusNodeInfo::new_for_xml('<node><interface/></node>');
            self::fail('an interface needs a name');
        } catch (GError) {
            $this->addToAssertionCount(1);
        }
    }

    public function testWhatIsLeftBehindIsCleanedUpAtShutdown(): void
    {
        // Registered and subscribed, never released: RSHUTDOWN's teardown unregisters and
        // unsubscribes (the keyed clears), and the destroy notifies GLib defers to an idle
        // find the callables gone. The exit path itself is tests/scripts/shutdown.php's.
        $conn = self::connection();
        $info = GDBusNodeInfo::new_for_xml(self::XML)->interfaces[0];
        $left = 'org.phpgtk4.Left';
        self::assertGreaterThan(0, $conn->register_object('/org/phpgtk4/Left', $info, fn() => null));
        self::assertGreaterThan(0, $conn->signal_subscribe(null, $left, null, null, null, 0, fn() => null));
    }

    /**
     * An exported group describes each action's parameter type as a D-Bus signature to the
     * client that asks, and GLib ended the process on a maybe type, which has none: exporting a
     * group that holds one is a ValueError. A group without one exports as before.
     */
    public function testAGroupWithATypeDBusCannotCarryIsNotExported(): void
    {
        $conn = self::connection();
        $group = new PhpActionGroup();
        $id = $conn->export_action_group('/org/phpgtk4/Actions', $group);
        self::assertGreaterThan(0, $id);
        $conn->unexport_action_group($id);

        $group->actions['pick'] = ['enabled' => true, 'parameter' => 'mi', 'state_type' => null, 'state' => null];
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage("holds 'pick', whose parameter type mi has no D-Bus form");
        $conn->export_action_group('/org/phpgtk4/Actions', $group);
    }

    /**
     * GLib describes an action the group announces after the export, and a PHP group can name any
     * type then: a maybe type is refused there (a ValueError for the handler) and the action is
     * described without a parameter, instead of ending the process.
     */
    public function testAnExportedGroupCannotNameATypeDBusCannotCarryLater(): void
    {
        $conn = self::connection();
        $group = new PhpActionGroup();
        $id = $conn->export_action_group('/org/phpgtk4/Later', $group);
        $group->actions['pick'] = ['enabled' => true, 'parameter' => 'mi', 'state_type' => null, 'state' => null];

        $captured = $this->captureHandlerException(function () use ($group): void {
            $group->emit('action-added', 'pick');
            for ($i = 0; $i < 20; $i++) {
                GLib::main_context_iteration(false);
            }
        });
        $conn->unexport_action_group($id);

        self::assertNotNull($captured, 'GLib asked for the type and the answer was refused');
        self::assertStringContainsString('Return value mi has no D-Bus form', $captured[0]);
    }

    /**
     * In Rethrow mode a PHP group whose list_actions() throws leaves the exception pending:
     * the export does not happen, so the path is free for the next one.
     */
    public function testAGroupThatThrowsListingItsActionsIsNotExported(): void
    {
        $conn = self::connection();
        $group = new PhpActionGroup();
        $group->listingFails = new \RuntimeException('no list today');
        Gtk::set_exception_mode(ExceptionMode::Rethrow);
        try {
            $conn->export_action_group('/org/phpgtk4/Thrown', $group);
            self::fail('exported');
        } catch (\RuntimeException $e) {
            self::assertSame('no list today', $e->getMessage());
        } finally {
            Gtk::set_exception_mode(ExceptionMode::Log);
        }
        $group->listingFails = null;
        $conn->unexport_action_group($conn->export_action_group('/org/phpgtk4/Thrown', $group));
    }

    /**
     * Exporting a group again asks it for its actions, and a PHP getter can pump the main loop
     * meanwhile: GLib then describes an action the exported group announced, and the group stays
     * held to the rule during the question - the description sees no parameter instead of ending
     * the process, and the export is refused for the maybe type.
     */
    public function testAGroupPumpingTheLoopWhileExportedAgainIsStillHeldToTheRule(): void
    {
        $conn = self::connection();
        $group = new PhpActionGroup();
        $id = $conn->export_action_group('/org/phpgtk4/Pumped', $group);
        $group->actions['pick'] = ['enabled' => true, 'parameter' => 'mi', 'state_type' => null, 'state' => null];
        $group->emit('action-added', 'pick');   // GLib describes it from an idle
        $group->whileListing = function (): void {
            for ($i = 0; $i < 20; $i++) {
                GLib::main_context_iteration(false);
            }
        };
        try {
            $conn->export_action_group('/org/phpgtk4/Pumped2', $group);
            self::fail('exported again');
        } catch (\ValueError $e) {
            self::assertStringContainsString("holds 'pick', whose parameter type mi", $e->getMessage());
        } finally {
            $group->whileListing = null;
            unset($group->actions['pick']);
            $conn->unexport_action_group($id);
        }
    }
}
