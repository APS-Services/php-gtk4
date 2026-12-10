<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GAsyncResult;
use Gtk4\GCancellable;
use Gtk4\GError;
use Gtk4\GLib;
use Gtk4\SoupCookie;
use Gtk4\WebKitCookieAcceptPolicy;
use Gtk4\WebKitCookieManager;
use Gtk4\WebKitCookiePersistentStorage;
use Gtk4\WebKitNetworkSession;
use PHPUnit\Framework\AssertionFailedError;

/**
 * Cookies in and out of a network session, which is what binding `SoupCookie` was for: the
 * manager takes a cookie value, stores it, hands it back and deletes it, all asynchronously.
 *
 * An ephemeral session, so nothing here touches the cookie store of a real profile.
 *
 * Skipped as a whole in a build without WebKit ({@see Features}).
 */
final class WebKitCookieManagerTest extends GtkTestCase
{
    private const URI = 'http://php-gtk4.test/';

    protected function setUp(): void
    {
        parent::setUp();
        Features::requires('webkit');
    }

    /** Pump the main loop until $until() holds, at most $seconds. */
    private static function pump(callable $until, float $seconds = 20.0): void
    {
        $deadline = microtime(true) + $seconds;
        while (!$until() && microtime(true) < $deadline) {
            GLib::main_context_iteration(false);
            usleep(1000);
        }
    }

    /**
     * The same read, but waiting for the store to hold $count of them.
     *
     * add_cookie_finish() reports that the write was *accepted*; the store itself lives in the
     * network process, and a read issued straight after can still answer with the old state -
     * which failed this suite twice on CI and once here. Polling turns that race into a wait,
     * and a cookie that never arrives still fails the assertion with the real count. manager()
     * closes the other half by waking the store before anything is written to it.
     *
     * @return list<SoupCookie>
     */
    private static function cookiesWhenThereAre(
        WebKitCookieManager $manager,
        int $count,
        string $uri = self::URI,
    ): array {
        $deadline = microtime(true) + 20.0;
        do {
            $cookies = self::cookiesOf($manager, $uri);
        } while (count($cookies) !== $count && microtime(true) < $deadline);
        if (count($cookies) !== $count) {
            self::fail(sprintf(
                '%s holds %d cookie(s) after 20 s, expected %d. %s',
                $uri,
                count($cookies),
                $count,
                self::whatTheStoreHolds($manager),
            ));
        }
        return $cookies;
    }

    /**
     * What a failed wait reports: the accept policy (libsoup's jar drops an added cookie under
     * Never and the add still reports success) and every cookie the store holds, for any host,
     * with the clock to read the expiry against. Only CI has lost a cookie so far, never a local
     * run: this is what tells the possible causes apart there.
     */
    private static function whatTheStoreHolds(WebKitCookieManager $manager): string
    {
        $policy = null;
        $manager->get_accept_policy(null, static function (
            WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$policy): void {
            $policy = $m->get_accept_policy_finish($result);
        });
        $all = null;
        $manager->get_all_cookies(null, static function (
            WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$all): void {
            $all = $m->get_all_cookies_finish($result);
        });
        self::pump(static function () use (&$policy, &$all): bool {
            return $policy !== null && $all !== null;
        });
        $held = array_map(static fn(SoupCookie $c): string => sprintf(
            '%s@%s%s expires %s',
            $c->get_name(),
            $c->get_domain(),
            $c->get_path(),
            $c->get_expires()?->format_iso8601() ?? 'never',
        ), $all ?? []);
        return sprintf(
            'Network process: %s when the session first answered, %s now. '
                . 'Accept policy: %s. All cookies: %s. Now: %s. Added again: %s. In a new session: %s.',
            self::$networkProcessesAtStart,
            self::networkProcesses(),
            $policy->name ?? 'no answer',
            $all === null ? 'no answer' : ($held === [] ? 'none' : implode(', ', $held)),
            gmdate('Y-m-d\TH:i:s\Z'),
            self::sticks($manager),
            self::sticks(WebKitNetworkSession::new_ephemeral()->get_cookie_manager()),
        );
    }

    /** What networkProcesses() said when manager()'s session had answered its first read. */
    private static string $networkProcessesAtStart = 'not recorded';

    /**
     * The PIDs of the WebKit network processes running now, or 'none'. An ephemeral session keeps
     * its cookies in that process only, and WebKit answers a write as done when the process is not
     * there or goes away under it, and starts a new one, with an empty store, on a later call. A
     * PID that changed between manager() and a failure says that is how a cookie was lost: issue
     * 106 was a network process that aborted (WebKitWebsiteDataManagerTest has the test of why).
     */
    private static function networkProcesses(): string
    {
        // pgrep matches the 15 characters the kernel keeps of "WebKitNetworkProcess"; reading /proc here
        // would warn about a process that just went, and GtkTestCase fails a test on any warning
        $pids = trim((string) shell_exec('pgrep -d, WebKitNetworkPr'));
        return $pids === '' ? 'none' : $pids;
    }

    /**
     * Whether a cookie added now comes back within 5 s: on the failed manager it tells a write
     * lost at the session's start from a session that stores nothing, and on a new session one
     * broken session from a broken network process.
     */
    private static function sticks(WebKitCookieManager $manager): string
    {
        try {
            self::add($manager, self::cookie('again'));
            $deadline = microtime(true) + 5.0;
            do {
                $names = array_map(
                    static fn(SoupCookie $c): string => $c->get_name(),
                    self::cookiesOf($manager),
                );
            } while (!in_array('again', $names, true) && microtime(true) < $deadline);
        } catch (AssertionFailedError $e) {
            // a network process that stopped answering: say so instead of replacing the report
            return 'no answer (' . $e->getMessage() . ')';
        }
        return in_array('again', $names, true) ? 'stored' : 'lost too';
    }

    /** The session of manager(), held for the length of a test. */
    private ?WebKitNetworkSession $session = null;

    private function manager(): WebKitCookieManager
    {
        $this->session = WebKitNetworkSession::new_ephemeral();
        $manager = $this->session->get_cookie_manager();
        // One read before any write. The store lives in a network process the session starts
        // lazily, and add_cookie_finish() reports that the *write was accepted*, not that the
        // store took it - a cookie added before the process answers for the first time went
        // missing on CI twice and here once, with add_cookie_finish() cheerfully returning true.
        // A round trip that comes back empty is proof the store is up and talking.
        self::assertSame([], self::cookiesOf($manager), 'the ephemeral store starts empty');
        self::$networkProcessesAtStart = self::networkProcesses();
        return $manager;
    }

    private static function cookie(string $name = 'session', string $value = 'abc123'): SoupCookie
    {
        return new SoupCookie($name, $value, 'php-gtk4.test', '/', 3600);
    }

    /** @return list<SoupCookie> */
    private static function cookiesOf(WebKitCookieManager $manager, string $uri = self::URI): array
    {
        $cookies = null;
        $manager->get_cookies($uri, null, static function (
            WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$cookies): void {
            $cookies = $m->get_cookies_finish($result);
        });
        self::pump(static function () use (&$cookies): bool {
            return $cookies !== null;
        });
        self::assertIsArray($cookies, 'get_cookies() never answered');
        return $cookies;
    }

    private static function add(WebKitCookieManager $manager, SoupCookie $cookie): void
    {
        $added = null;
        $manager->add_cookie($cookie, null, static function (
            WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$added): void {
            $added = $m->add_cookie_finish($result);
        });
        self::pump(static function () use (&$added): bool {
            return $added !== null;
        });
        self::assertTrue($added, 'add_cookie() never reported back');
    }

    public function testACookieGoesInAndComesBackOut(): void
    {
        $manager = $this->manager();
        self::add($manager, self::cookie());

        $cookies = self::cookiesWhenThereAre($manager, 1);
        self::assertCount(1, $cookies);
        self::assertInstanceOf(SoupCookie::class, $cookies[0]);
        self::assertSame('session', $cookies[0]->get_name());
        self::assertSame('abc123', $cookies[0]->get_value());
        self::assertSame('php-gtk4.test', $cookies[0]->get_domain());
    }

    public function testDeletingTakesItBackOut(): void
    {
        $manager = $this->manager();
        self::add($manager, self::cookie());
        self::assertCount(1, self::cookiesWhenThereAre($manager, 1));

        $deleted = null;
        $manager->delete_cookie(self::cookie(), null, static function (
            WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$deleted): void {
            $deleted = $m->delete_cookie_finish($result);
        });
        self::pump(static function () use (&$deleted): bool {
            return $deleted !== null;
        });

        self::assertTrue($deleted);
        self::assertSame([], self::cookiesWhenThereAre($manager, 0));
    }

    /** get_all_cookies() answers with every cookie of the session, whatever the host. */
    public function testAllCookiesSeesEveryHost(): void
    {
        $manager = $this->manager();
        self::add($manager, self::cookie('one'));
        self::add($manager, new SoupCookie('two', 'v', 'other.test', '/', 3600));

        $all = null;
        $manager->get_all_cookies(null, static function (
            WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$all): void {
            $all = $m->get_all_cookies_finish($result);
        });
        self::pump(static function () use (&$all): bool {
            return $all !== null;
        });

        self::assertIsArray($all);
        $names = array_map(static fn(SoupCookie $c): string => $c->get_name(), $all);
        sort($names);
        self::assertSame(['one', 'two'], $names);
    }

    /** A cookie for another host is not handed out for this one. */
    public function testCookiesAreFetchedPerUri(): void
    {
        $manager = $this->manager();
        self::add($manager, self::cookie());

        self::assertSame([], self::cookiesWhenThereAre($manager, 0, 'http://elsewhere.test/'));
    }

    /**
     * A failed list-returning finish() has to throw rather than answer with an empty list: an
     * empty list is a legitimate result too, so only the GError tells them apart. An already
     * cancelled GCancellable makes the failure deterministic.
     */
    public function testACancelledFetchThrowsInsteadOfAnsweringEmpty(): void
    {
        $manager = $this->manager();
        self::add($manager, self::cookie());

        $cancellable = new GCancellable();
        $cancellable->cancel();
        $outcome = null;
        $manager->get_cookies(self::URI, $cancellable, static function (
            WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$outcome): void {
            try {
                $outcome = $m->get_cookies_finish($result);
            } catch (GError $e) {
                $outcome = $e;
            }
        });
        self::pump(static function () use (&$outcome): bool {
            return $outcome !== null;
        });

        self::assertInstanceOf(GError::class, $outcome, 'a cancelled fetch is an error, not []');
    }

    /**
     * An ephemeral session keeps its cookies in memory, and WebKit only refuses a file for them
     * with a GLib CRITICAL: the binding refuses it first, as the object being in the wrong state.
     */
    public function testAnEphemeralSessionRefusesPersistentStorage(): void
    {
        $manager = WebKitNetworkSession::new_ephemeral()->get_cookie_manager();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('ephemeral session');
        $manager->set_persistent_storage(sys_get_temp_dir() . '/php-gtk4-cookies', WebKitCookiePersistentStorage::Text);
    }

    /** A persistent session takes the file; its own private directory, not the real profile. */
    public function testAPersistentSessionTakesPersistentStorage(): void
    {
        $profile = sys_get_temp_dir() . '/php-gtk4-cookies-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($profile, 0o700));
        // the network process may still write there after the test; remove it at the very end
        register_shutdown_function(static function () use ($profile): void {
            exec('rm -rf ' . escapeshellarg($profile));
        });
        $this->session = new WebKitNetworkSession("$profile/data", "$profile/cache");
        self::assertFalse($this->session->is_ephemeral());

        $this->session->get_cookie_manager()
            ->set_persistent_storage("$profile/cookies.txt", WebKitCookiePersistentStorage::Text);
        $this->addToAssertionCount(1);  // no exception and no GLib CRITICAL (GtkTestCase)
    }

    /**
     * The manager's dispose reads its session, which only keeps a bare pointer to it: a manager
     * that outlived the session PHP dropped ended the process when it went too. Its handle keeps
     * the session's alive (object_hold_owner()).
     */
    public function testTheManagerKeepsItsSessionAlive(): void
    {
        $manager = WebKitNetworkSession::new_ephemeral()->get_cookie_manager();
        $manager->set_accept_policy(WebKitCookieAcceptPolicy::Never);
        self::assertSame([], self::cookiesOf($manager), 'the session is still there to answer');
        unset($manager);  // the crash was here
        $this->addToAssertionCount(1);  // the next test asserts the hold itself
    }

    /**
     * And the session goes as soon as both are dropped, without waiting for a collection: the
     * manager's handle holds a plain reference, so the session's GObject never holds it in turn.
     */
    public function testASessionWhoseManagerWasAskedForIsStillFreed(): void
    {
        $session = WebKitNetworkSession::new_ephemeral();
        $session->get_cookie_manager()->set_accept_policy(WebKitCookieAcceptPolicy::Never);
        $manager = $session->get_cookie_manager();
        self::assertSame($manager, $session->get_cookie_manager(), 'one handle while PHP holds it');
        $weak = \WeakReference::create($session);
        unset($session);
        self::assertNotNull($weak->get(), 'the manager keeps it');

        unset($manager);

        self::assertNull($weak->get());
    }

    /**
     * A manager handed to a callback is a new handle once the getter's has gone (wrap() of the
     * source object): it keeps the session alive the same way (core/object, rewrap_borrowed()).
     */
    public function testAManagerHandedToACallbackKeepsItsSessionAlive(): void
    {
        $session = WebKitNetworkSession::new_ephemeral();
        $kept = null;
        $session->get_cookie_manager()->add_cookie(self::cookie(), null, static function (
            WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$kept): void {
            $m->add_cookie_finish($result);
            $kept = $m;
        });
        self::pump(static function () use (&$kept): bool {
            return $kept !== null;
        });
        self::assertInstanceOf(WebKitCookieManager::class, $kept);
        $weak = \WeakReference::create($session);
        unset($session);
        self::assertNotNull($weak->get(), 'the callback\'s manager keeps it');

        $kept = null;  // the crash was here when the session had gone first

        self::assertNull($weak->get());
    }
}
