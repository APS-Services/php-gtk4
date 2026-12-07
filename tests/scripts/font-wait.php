<?php

declare(strict_types=1);

// ShutdownTest::testExitWaitsForTheFontconfigLoad(): a Gtk::init() without a display, which still
// starts Pango's fontconfig thread, then an immediate exit.
var_dump(Gtk4\Gtk::init());
echo "exiting\n";
