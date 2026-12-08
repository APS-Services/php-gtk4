--TEST--
Shutdown frees a handle's dependents before it, deepest first, whatever their slots
--EXTENSIONS--
gtk4
--SKIPIF--
<?php
require __DIR__ . '/skipif-display.inc';
if (!class_exists(Gtk4\WebKitNetworkSession::class)) {
    die("skip needs a build with WebKit\n");
}
?>
--FILE--
<?php
// A cookie manager's dispose reads its session through a bare pointer, and a find controller's
// its web view, so their handles hold their owners' (object_borrow_from_owner(), src/core/object).
// Refcounting frees them in that order; what a cycle keeps until shutdown the object store frees
// by slot, from the top down, and here every dependent sits below its owner: the owner went
// first and the dependent's dispose crashed.
use Gtk4\Gtk;
use Gtk4\GtkBox;
use Gtk4\GtkOrientation;
use Gtk4\WebKitNetworkSession;
use Gtk4\WebKitWebView;

Gtk::init();
$cycle = new stdClass();
$cycle->self = $cycle;                  // freed by the shutdown, not by refcounting

// one level: a session and its cookie manager
$filler = new stdClass();
$session = WebKitNetworkSession::new_ephemeral();
unset($filler);                         // a free slot below the session's...
$cycle->manager = $session->get_cookie_manager();  // ...which the manager's handle takes
$cycle->session = $session;
unset($session);

// two levels: a box, its child web view (get_first_child() holds the box) and the view's find
// controller - the box goes first, and the controller and then the view before it
$fillers = [new stdClass(), new stdClass(), new stdClass()];
$box = new GtkBox(GtkOrientation::Vertical, 0);
$fillers = [];                          // free slots below the box's
$box->append(new WebKitWebView(WebKitNetworkSession::new_ephemeral()));
$view = $box->get_first_child();
assert($view instanceof WebKitWebView);
$cycle->controller = $view->get_find_controller();
$cycle->view = $view;
$cycle->box = $box;
unset($box, $view, $cycle);

gc_disable();
echo "the cycle outlives the script\n";
?>
--EXPECTF--
%Athe cycle outlives the script
