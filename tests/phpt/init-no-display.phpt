--TEST--
Gtk::init() returns false instead of aborting when the backend cannot connect, on every call
--EXTENSIONS--
gtk4
--ENV--
GDK_BACKEND=x11
DISPLAY=
WAYLAND_DISPLAY=
--FILE--
<?php
var_dump(Gtk4\Gtk::init());
var_dump(Gtk4\Gtk::init());  // GTK counts the failed attempt as initialised
echo "still alive\n";
?>
--EXPECT--
bool(false)
bool(false)
still alive
