// $obj->connect(string $signal, callable $handler): int
//
// A GClosure with a custom marshaller receiving GValue arrays - no varargs,
// so every parameter type the marshal bridge knows is supported and unknown
// ones fail per-signal instead of corrupting the stack. The callable is
// resolved once at connect time (zend_fcall_info_cache) and invoked with
// zend_call_function directly.
#pragma once
#include "php_gtk4.h"

namespace phpgtk {

// A floating GClosure invoking `callable` through the same GValue-array marshaller connect()
// uses, with `origin` naming it at the exception boundary. The caller owns the reference
// (g_closure_sink() it or hand it to something that does) and is responsible for tracking it
// with core/teardown if it outlives the request.
GClosure *php_closure_new(zval *callable, zend_string *origin);
// The `data` of every such closure: G_SIGNAL_MATCH_DATA finds the handlers PHP connected.
gpointer php_closure_mark();
// RSHUTDOWN (core/teardown): drop the callable now, while Zend is up, of a closure someone else
// (GTK, from a GtkBuilder scope) may still hold; the closure then never runs again.
void php_closure_release(GClosure *closure);
// The callable a php_closure_new() closure keeps, for the instance's handle to report to the
// cycle collector (teardown_callables_of()). Valid while the closure is.
zval *php_closure_callable(GClosure *closure);
// Release the PHP half of this thread's closures that GLib finalized on a thread of its own (a
// threaded type's last reference dropped on its worker). php_closure_new() and RSHUTDOWN call it.
void closure_reap_orphans();
// Implements connect()/connect_after(); parses its own arguments.
void signal_connect_method(INTERNAL_FUNCTION_PARAMETERS, bool after);
// Implements emit(); parses its own arguments.
void signal_emit_method(INTERNAL_FUNCTION_PARAMETERS);
// For an emission hook (which runs before any handler): whether the emission of `signal_id` on
// `instance` now starting is one GObject::emit() started. Answers true once.
bool emission_from_php(gpointer instance, guint signal_id);
// Throws a LogicException naming `caller` and answers false when the signal `query` is one that
// crashes, aborts or complains when emitted by hand on `obj` in its present state (EMIT_GUARDS,
// src/gen_emit_guards.h), or a list model's `items-changed` or a filter's or sorter's `changed`
// that callback_allows_change() refuses.
bool emit_allowed(GObject *obj, const GSignalQuery &query, const char *caller);
// Implements list_signals(); parses its own (no) arguments.
void signal_list_method(INTERNAL_FUNCTION_PARAMETERS);

}  // namespace phpgtk
