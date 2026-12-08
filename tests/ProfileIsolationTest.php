<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\WebKitNetworkSession;
use PhpGtk4\Tests\Generated\WebKitNetworkSessionSmokeTest;

/**
 * The suite stays out of the user's own data. Every run wrote into the real WebKit profile
 * (`~/.local/share/webkitgtk`, `~/.cache/webkitgtk`): the generated WebKitNetworkSession smoke
 * test round-tripped ITP on a persistent session there, and whatever runs on WebKit's default
 * session (`new WebKitWebView()`, EveryClassTest's `new WebKitNetworkSession()`) its cache, HSTS
 * store and media keys.
 */
final class ProfileIsolationTest extends GtkTestCase
{
    /** tests/run.sh hands the run XDG directories of its own, removed when it ends. */
    public function testTheSuiteRunsOnPrivateXdgDirectories(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('tests/run.cmd: no XDG directories and no WebKit on Windows');
        }
        foreach (['XDG_DATA_HOME', 'XDG_CACHE_HOME', 'XDG_CONFIG_HOME', 'XDG_STATE_HOME'] as $var) {
            $dir = getenv($var);
            self::assertIsString($dir, "$var is not set: run the suite through tests/run.sh");
            self::assertStringContainsString('/php-gtk4-xdg.', $dir, "$var is not the run's own");
        }
    }

    /** SMOKE_FACTORIES (gen/gir/config.php): the generated test builds an ephemeral session. */
    public function testTheNetworkSessionSmokeTestUsesAnEphemeralSession(): void
    {
        Features::requires('webkit');
        $smoke = new WebKitNetworkSessionSmokeTest('testConstructs');
        $subject = new \ReflectionMethod($smoke, 'subject')->invoke($smoke);

        self::assertInstanceOf(WebKitNetworkSession::class, $subject);
        self::assertTrue($subject->is_ephemeral());
    }
}
