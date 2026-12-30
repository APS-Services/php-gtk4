#!/usr/bin/env bash
# Runs the PHPUnit suite against ./gtk4.so under Xvfb, with gtk3 filtered out
# of the loaded extensions (bin/php-gtk4). Extra args go to phpunit:
#   ./tests/run.sh                          # whole suite
#   ./tests/run.sh --filter SignalTest      # one class
#   ./tests/run.sh --filter 'testReturnValue'
#   PHP=php8.6 GTK4_SO=/path/gtk4.so ./tests/run.sh
set -euo pipefail
cd "$(dirname "$0")/.."
export PHP=${PHP:-php8.6}
export GTK4_SO=${GTK4_SO:-./gtk4.so}
# Xvfb has no GPU: GL there is Mesa's software rasterizer (llvmpipe), never a driver.
export LIBGL_ALWAYS_SOFTWARE=1
if [[ ${GTK4_TEST_GL:-} == 1 ]]; then
    # GTK4_TEST_GL=1: GTK's GL renderer, the one the applications get on real hardware (tests.yml's
    # gl job). GTK falls back to cairo without a word when GL does not come up, even forced:
    # RenderNodeTest::testAWindowGetsTheRendererTheRunAskedFor is what fails then.
    export GSK_RENDERER=${GSK_RENDERER:-ngl}
else
    # By default the cairo renderer, so GTK never initialises EGL (avoids "libEGL warning: DRI3
    # error" noise and any GL-driver flakiness)...
    export GSK_RENDERER=${GSK_RENDERER:-cairo}
    # ...and keep GDK from initialising GL at all (Mesa's llvmpipe leaks thread pools under
    # valgrind/LSan on CI runners, and Xvfb prints libEGL DRI3 warnings on stderr).
    # GTK 4.14 (the CI floor) honours GDK_DEBUG=gl-disable; GDK_DISABLE=gl is the 4.16+ spelling and
    # is ignored on 4.14 - and setting both makes 4.14 ignore GDK_DEBUG, while 4.16+ prints
    # "Unrecognized value" on stderr for the old one. So set the one this GTK knows (ci.sh does the same).
    if pkg-config --atleast-version=4.16 gtk4 2>/dev/null; then
        export GDK_DISABLE=${GDK_DISABLE:-gl}
    else
        export GDK_DEBUG=${GDK_DEBUG:-gl-disable}
    fi
fi
# GTK's test accessibility backend, not AT-SPI: there is no accessibility bus under Xvfb (AT-SPI
# warned "Unable to acquire the address of the accessibility bus" on runners with a session bus
# but no a11y service), and unlike `none` it keeps the accessible attributes a widget is given,
# which AccessibleTest reads back.
export GTK_A11Y=${GTK_A11Y:-test}
# GDK prefers Wayland over the DISPLAY xvfb-run provides when WAYLAND_DISPLAY is set in the
# developer's session - the suite would then run on the real compositor (and hit a GTK
# Wayland-backend heap corruption on 4.14). Pin the X11 backend: Xvfb is the target.
# Forced, not defaulted: ${GDK_BACKEND:-x11} keeps an inherited GDK_BACKEND=wayland, which
# is exactly the case this guards against - a desktop session exports it. Unset the socket
# too, or GDK still finds the compositor.
export GDK_BACKEND=x11
unset WAYLAND_DISPLAY
# WebKitGTK runs its web and network processes inside a bubblewrap sandbox. A GitHub runner
# denies the network-namespace setup it wants ("bwrap: loopback: Failed RTM_NEWADDR: Operation
# not permitted"), and a launch that fails that way takes the whole PHP process down with it:
# "ERROR **: Connection: failed to receive credentials", SIGTRAP, no test named. The suite loads
# nothing but its own local HTML, so the sandbox buys it nothing - turn it off. Defaulted rather
# than forced: an environment that already sets the variable keeps its own value.
# Ignored entirely by a build without --enable-gtk4-webkit.
export WEBKIT_DISABLE_SANDBOX_THIS_IS_DANGEROUS=${WEBKIT_DISABLE_SANDBOX_THIS_IS_DANGEROUS:-1}
# Never run the suite under xdebug: its develop-mode observer segfaults at
# request shutdown after ReflectionMethod::invoke() on internal methods
# (EveryClassTest), and it slows everything down. The stress/ASan runs use
# php -n and never load it.
export XDEBUG_MODE=off
[[ -x vendor/bin/phpunit ]] || { echo "vendor/bin/phpunit missing - run: $PHP /usr/local/bin/composer install" >&2; exit 1; }
# PHP_GTK4_ENV (optional): extra VAR=value pairs bin/php-gtk4 applies to its php
# processes only (ci.sh --only=asan uses it for LD_PRELOAD=libasan etc.).
export PHP_GTK4_ENV=${PHP_GTK4_ENV:-}
# gtk4.diagnostics is left at its default (warning), so the suite runs what ships: GLib's own
# CRITICAL/WARNING messages arrive as PHP warnings that GtkTestCase collects and fails the
# causing test on.
# A private session bus for the run (GDBusTest, and GTK's own portal lookups): GTK connects
# to the session bus at init and GLib keeps that connection as the process's singleton, so a
# GTestDBus started inside a test is bypassed - and stalls 30 s on finalize waiting for a
# connection GTK holds. dbus-run-session gives the whole process its own bus instead; where
# it is missing (a runner without dbus) the suite runs on whatever bus the environment has
# and the D-Bus tests skip themselves when there is none.
BUS=()
if command -v dbus-run-session >/dev/null 2>&1; then
    BUS=(dbus-run-session --config-file=tests/dbus-session.conf --)
fi
# Private XDG directories for the run, removed afterwards: whatever the suite builds on WebKit's
# default network session (a `new WebKitWebView()`, EveryClassTest's `new WebKitNetworkSession()`)
# wrote its disk cache, HSTS store, media keys and storage salt into the user's real WebKit
# profile, and other libraries their state into the user's real config (WebKit's spell checker a
# personal dictionary). Forced, like GDK_BACKEND: the user's own directories are what this keeps
# the suite out of.
xdg=$(mktemp -d "${TMPDIR:-/tmp}/php-gtk4-xdg.XXXXXX")
trap 'rm -rf "$xdg"' EXIT
export XDG_DATA_HOME=$xdg/data XDG_CACHE_HOME=$xdg/cache XDG_CONFIG_HOME=$xdg/config XDG_STATE_HOME=$xdg/state
# GTK's own print preview starts a program on the PDF it rendered, evince unless the settings name
# another: one that only deletes the files (PrintTest).
mkdir -p "$xdg/config/gtk-4.0"
printf '[Settings]\ngtk-print-preview-command=rm -f %%s %%f\n' > "$xdg/config/gtk-4.0/settings.ini"
"${BUS[@]}" xvfb-run -a bin/php-gtk4 vendor/bin/phpunit "$@"
