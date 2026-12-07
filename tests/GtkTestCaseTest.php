<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GtkAboutDialog;
use Gtk4\GtkWindow;
use PHPUnit\Framework\AssertionFailedError;

/** The gates GtkTestCase::tearDown() applies to every GTK test. */
final class GtkTestCaseTest extends GtkTestCase
{
    /**
     * A toplevel lives until it is destroyed: one a test drops fails that test, and is gone
     * for the next one.
     */
    public function testATestThatLeavesAToplevelFails(): void
    {
        new GtkWindow();
        $this->ownWindow(new GtkAboutDialog());
        try {
            $this->tearDown();
            $message = null;
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();
        }
        $this->setUp();

        self::assertSame('this test left toplevels behind: Gtk4\GtkWindow', $message, 'ownWindow() is not a leak');
        self::assertSame([], GtkWindow::list_toplevels(), 'both were destroyed: the leak with the failure');
    }
}
