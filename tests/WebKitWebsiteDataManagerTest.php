<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GAsyncResult;
use Gtk4\GLib;
use Gtk4\SoupCookie;
use Gtk4\WebKitNetworkSession;
use Gtk4\WebKitWebsiteData;
use Gtk4\WebKitWebsiteDataManager;
use Gtk4\WebKitWebsiteDataTypes;

/**
 * The stored-data side of a network session: what a web view has left behind, and clearing it.
 *
 * `clear()` is here because it is the one member of this class whose parameter is a `GTimeSpan` -
 * a GIR alias for `gint64` that the generator used to skip the method over; `remove()` because
 * its `GList` of sites is a hand-written override. Everything else on the class round-trips and
 * is covered by the generated smoke test. Both run on ephemeral sessions, so they never touch
 * a real profile.
 *
 * Skipped as a whole in a build without WebKit ({@see Features}).
 */
final class WebKitWebsiteDataManagerTest extends GtkTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Features::requires('webkit');
    }

    /** The manager of a fresh ephemeral session: what clear() clears is never the user's profile. */
    private function manager(): WebKitWebsiteDataManager
    {
        $this->session = WebKitNetworkSession::new_ephemeral();
        return $this->session->get_website_data_manager();
    }

    /** Pump the main loop until $until() holds, at most $seconds (a network process has to start). */
    private static function pump(callable $until, float $seconds = 20.0): void
    {
        $deadline = microtime(true) + $seconds;
        while (!$until() && microtime(true) < $deadline) {
            GLib::main_context_iteration(false);
            usleep(1000);
        }
    }

    /**
     * A `GTimeSpan` is microseconds, and 0 means "everything, however old". The call is
     * asynchronous, so the answer is the finish() inside the callback.
     */
    public function testClearingDataOfATimespanAnswersThroughTheCallback(): void
    {
        $manager = $this->manager();
        $cleared = null;

        $manager->clear(
            WebKitWebsiteDataTypes::MEMORY_CACHE | WebKitWebsiteDataTypes::SESSION_STORAGE,
            0,
            null,
            static function (WebKitWebsiteDataManager $m, GAsyncResult $result) use (&$cleared): void {
                $cleared = $m->clear_finish($result);
            },
        );

        // By reference: an arrow function would capture $cleared as it is now (null) and the
        // pump would never see the callback land.
        self::pump(static function () use (&$cleared): bool {
            return $cleared !== null;
        });
        self::assertTrue($cleared, 'clear() never reported back');
    }

    /** An hour of history is as valid a span as all of it, and the last hour of a fresh profile is empty. */
    public function testATimespanIsMicroseconds(): void
    {
        $manager = $this->manager();
        $cleared = null;

        $manager->clear(
            WebKitWebsiteDataTypes::MEMORY_CACHE,
            3600 * 1000 * 1000,
            null,
            static function (WebKitWebsiteDataManager $m, GAsyncResult $result) use (&$cleared): void {
                $cleared = $m->clear_finish($result);
            },
        );

        self::pump(static function () use (&$cleared): bool {
            return $cleared !== null;
        });
        self::assertTrue($cleared);
    }

    /**
     * No callback is a legal fire-and-forget - WebKit is handed a null callback rather than a
     * trampoline into a callable nothing holds. The manager still works afterwards, which is
     * what the second, answered clear proves.
     */
    public function testClearingWithoutACallbackIsAllowed(): void
    {
        $manager = $this->manager();
        $manager->clear(WebKitWebsiteDataTypes::MEMORY_CACHE, 0, null, null);

        $cleared = null;
        $manager->clear(
            WebKitWebsiteDataTypes::MEMORY_CACHE,
            0,
            null,
            static function (WebKitWebsiteDataManager $m, GAsyncResult $result) use (&$cleared): void {
                $cleared = $m->clear_finish($result);
            },
        );
        self::pump(static function () use (&$cleared): bool {
            return $cleared !== null;
        });
        self::assertTrue($cleared);
    }

    /**
     * An ephemeral session keeps no ITP statistics, and asking for them once ITP was on aborted
     * WebKit's network process (a release assertion in WebResourceLoadStatisticsStore): every
     * ephemeral session lost its cookies and storage with it, some time after the call and with
     * nothing reported - which is how WebKitCookieManagerTest lost a cookie on CI after the
     * sweeps had made this call (issue 106). Both ways to ask are refused.
     */
    public function testAnEphemeralSessionRefusesTheItpSummary(): void
    {
        $this->session = WebKitNetworkSession::new_ephemeral();
        $this->session->set_itp_enabled(true);

        foreach ([$this->session, $this->session->get_website_data_manager()] as $asked) {
            try {
                $asked->get_itp_summary(null, null);
                self::fail($asked::class . '::get_itp_summary() went through on an ephemeral session');
            } catch (\LogicException $e) {
                self::assertStringContainsString('ephemeral session keeps no ITP statistics', $e->getMessage());
            }
        }
    }

    /** A persistent session does keep them: the guard refuses the ephemeral one only. */
    public function testAPersistentSessionAnswersTheItpSummary(): void
    {
        $profile = sys_get_temp_dir() . '/php-gtk4-itp-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($profile, 0o700));
        // the network process may still write there after the test; remove it at the very end
        register_shutdown_function(static function () use ($profile): void {
            exec('rm -rf ' . escapeshellarg($profile));
        });
        $this->session = new WebKitNetworkSession("$profile/data", "$profile/cache");
        $this->session->set_itp_enabled(true);

        $summary = null;
        $this->session->get_website_data_manager()->get_itp_summary(null, static function (
            WebKitWebsiteDataManager $m,
            GAsyncResult $result,
        ) use (&$summary): void {
            $summary = $m->get_itp_summary_finish($result);
        });
        self::pump(static function () use (&$summary): bool {
            return $summary !== null;
        });

        self::assertSame([], $summary, 'no third party was seen, and the question was answered');
    }

    /** The session has to outlive its managers, so it is held for the length of a test. */
    private ?WebKitNetworkSession $session = null;

    private const DOMAIN = 'php-gtk4.test';

    /**
     * The data manager of a fresh ephemeral session that holds one cookie for {@see DOMAIN}.
     * The cookie store lives in a network process the session starts lazily: the first read
     * wakes it before anything is written (WebKitCookieManagerTest::manager() says why).
     */
    private function managerWithACookie(): WebKitWebsiteDataManager
    {
        $this->session = WebKitNetworkSession::new_ephemeral();
        $cookies = $this->session->get_cookie_manager();
        $read = null;
        $cookies->get_cookies('http://' . self::DOMAIN . '/', null, static function (
            \Gtk4\WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$read): void {
            $read = $m->get_cookies_finish($result);
        });
        self::pump(static function () use (&$read): bool {
            return $read !== null;
        });
        self::assertSame([], $read, 'the ephemeral store starts empty');

        $added = null;
        $cookies->add_cookie(new SoupCookie('k', 'v', self::DOMAIN, '/', 3600), null, static function (
            \Gtk4\WebKitCookieManager $m,
            GAsyncResult $result,
        ) use (&$added): void {
            $added = $m->add_cookie_finish($result);
        });
        self::pump(static function () use (&$added): bool {
            return $added !== null;
        });
        self::assertTrue($added, 'add_cookie() never reported back');
        return $this->session->get_website_data_manager();
    }

    /** @return list<WebKitWebsiteData> the sites holding cookies */
    private static function sitesWithCookies(WebKitWebsiteDataManager $manager): array
    {
        $data = null;
        $manager->fetch(WebKitWebsiteDataTypes::COOKIES, null, static function (
            WebKitWebsiteDataManager $m,
            GAsyncResult $result,
        ) use (&$data): void {
            $data = $m->fetch_finish($result);
        });
        self::pump(static function () use (&$data): bool {
            return $data !== null;
        });
        self::assertIsArray($data, 'fetch() never answered');
        return $data;
    }

    /** @return list<string> */
    private static function names(WebKitWebsiteDataManager $manager): array
    {
        return array_map(static fn(WebKitWebsiteData $d): string => $d->get_name(), self::sitesWithCookies($manager));
    }

    /** @param list<WebKitWebsiteData> $sites */
    private static function remove(WebKitWebsiteDataManager $manager, array $sites): bool
    {
        $removed = null;
        $manager->remove(WebKitWebsiteDataTypes::COOKIES, $sites, null, static function (
            WebKitWebsiteDataManager $m,
            GAsyncResult $result,
        ) use (&$removed): void {
            $removed = $m->remove_finish($result);
        });
        self::pump(static function () use (&$removed): bool {
            return $removed !== null;
        });
        self::assertIsBool($removed, 'remove() never reported back');
        return $removed;
    }

    /** What fetch() hands out is what remove() takes: the site is gone afterwards. */
    public function testRemoveTakesAFetchedSiteOut(): void
    {
        $manager = $this->managerWithACookie();
        self::assertSame([self::DOMAIN], self::namesWhen($manager, [self::DOMAIN]));

        self::assertTrue(self::remove($manager, self::sitesWithCookies($manager)));
        self::assertSame([], self::namesWhen($manager, []));
    }

    /**
     * The sites holding cookies, read until they are $want or 20 s passed: the store lives in the
     * network process, and a read straight after a write can still see the old state
     * (WebKitCookieManagerTest::cookiesWhenThereAre() says why).
     *
     * @param list<string> $want
     * @return list<string>
     */
    private static function namesWhen(WebKitWebsiteDataManager $manager, array $want): array
    {
        $deadline = microtime(true) + 20.0;
        do {
            $names = self::names($manager);
        } while ($names !== $want && microtime(true) < $deadline);
        return $names;
    }

    public function testEveryElementMustBeWebsiteData(): void
    {
        $this->session = WebKitNetworkSession::new_ephemeral();
        $manager = $this->session->get_website_data_manager();
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage(
            'Argument #2 ($website_data) must be a list of WebKitWebsiteData, string found in it',
        );
        self::opaque([$manager, 'remove'])(WebKitWebsiteDataTypes::COOKIES, ['php-gtk4.test'], null, null);
    }

    /** WebKit refuses an empty list with a critical and never answers, so the binding refuses it first. */
    public function testAnEmptyListIsRefused(): void
    {
        $this->session = WebKitNetworkSession::new_ephemeral();
        $manager = $this->session->get_website_data_manager();
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #2 ($website_data) must not be empty');
        $manager->remove(WebKitWebsiteDataTypes::COOKIES, [], null, null);
    }
}
