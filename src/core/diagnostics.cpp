#include "diagnostics.h"

#include "boxed.h"
#include "globals.h"

#include <algorithm>
#include <cstdarg>
#include <cstring>
#include <string>
#include <utility>
#include <vector>

namespace phpgtk {

namespace {

// Whether this thread runs a request, claimed at RINIT and given up at RSHUTDOWN. GLib logs
// and calls handlers from its own worker threads (gio, fontconfig), which have no request and
// must never touch the module globals or run PHP; this is the only check that works before GTK
// is initialised, when mainloop.cpp does not know the GUI thread yet. Per thread, so a second
// ZTS request does not take the first one's thread away from it.
thread_local bool request_thread = false;
// A QuietProbe is alive on this thread.
thread_local bool quiet = false;

// The zend_interrupt_function we displaced (another extension's, or none).
void (*previous_interrupt)(zend_execute_data *) = nullptr;

// The levels G_DEBUG=fatal-criticals or fatal-warnings made fatal, read once at MINIT. The writer
// never sees G_LOG_FLAG_FATAL on a g_critical(): g_log_default_handler() strips it, and g_logv()
// aborts once the writer returns. Process-wide like the mask it copies, written only there.
// shortcut: a per-domain g_log_set_fatal_mask() or a later g_log_set_always_fatal() is not seen
// (nothing in GTK sets either); read the masks per message if that shows up.
unsigned always_fatal = 0U;

// Diagnostic::type of an entry diagnostics_flush() has taken: no E_* level is 0.
constexpr int reported = 0;

// Whether a message arriving here belongs to a request we may report into.
bool ours() {
  return request_thread;
}

// Remember a message and ask the VM to stop at its next safe point. Runs inside GTK
// frames, so it only reads the engine (the executed file/line) and never calls into it.
void record(int type, std::string text) {
  Diagnostic entry;
  entry.type = type;
  entry.message = std::move(text);
  zend_string *file = zend_get_executed_filename_ex();
  if (file != nullptr) {
    entry.filename.assign(ZSTR_VAL(file), ZSTR_LEN(file));
    entry.lineno = zend_get_executed_lineno();
  }
  if (type == E_ERROR) GTK4_G(diagnostic_fatal_queued) = true;
  GTK4_G(diagnostics).push_back(std::move(entry));
  zend_atomic_bool_store_ex(&EG(vm_interrupt), true);
}

// GLogWriterFunc: GLib's diagnostics, recorded for the next safe point (see the header).
GLogWriterOutput writer(GLogLevelFlags level, const GLogField *fields, gsize n_fields, gpointer) {
  const auto bits = static_cast<unsigned>(level);
  const unsigned reportable = static_cast<unsigned>(G_LOG_LEVEL_CRITICAL) |
                              static_cast<unsigned>(G_LOG_LEVEL_WARNING) |
                              static_cast<unsigned>(G_LOG_LEVEL_MESSAGE);
  // A fatal message (G_LOG_LEVEL_ERROR, or a level G_DEBUG=fatal-criticals or fatal-warnings made
  // fatal) goes to GLib's writer whatever the mode, even under a QuietProbe: after a g_log() GLib
  // aborts once we return, so recorded it would never be reported and its text is all that says
  // why the process ended; for a structured message the default writer is what applies G_DEBUG.
  const unsigned fatal = static_cast<unsigned>(G_LOG_FLAG_FATAL) |
                         static_cast<unsigned>(G_LOG_LEVEL_ERROR) | always_fatal;
  if ((bits & fatal) != 0U) return g_log_writer_default(level, fields, n_fields, nullptr);
  // A QuietProbe on this thread: its caller reports the problem itself.
  if (quiet) return G_LOG_WRITER_HANDLED;
  // Not our thread (no request to report into), or a level below advice: INFO and DEBUG stay
  // with GLib's own writer, which already honours G_MESSAGES_DEBUG.
  if (!ours() || (bits & reportable) == 0U) {
    return g_log_writer_default(level, fields, n_fields, nullptr);
  }
  const DiagnosticsMode mode = GTK4_G(diagnostics_mode);
  if (mode == DiagnosticsMode::Stderr) {
    return g_log_writer_default(level, fields, n_fields, nullptr);
  }
  if (mode == DiagnosticsMode::Off) return G_LOG_WRITER_HANDLED;
  // Raised while one is being reported, i.e. by the error handler it is reported to: queued, it
  // would go back to that handler, which may raise it again on every call - a loop with no end.
  if (GTK4_G(reporting_diagnostic)) return g_log_writer_default(level, fields, n_fields, nullptr);

  const char *domain = nullptr;
  const char *message = nullptr;
  for (gsize i = 0; i < n_fields; i++) {
    if (strcmp(fields[i].key, "GLIB_DOMAIN") == 0) {
      domain = static_cast<const char *>(fields[i].value);
    } else if (strcmp(fields[i].key, "MESSAGE") == 0) {
      message = static_cast<const char *>(fields[i].value);
    }
  }
  if (message == nullptr) return g_log_writer_default(level, fields, n_fields, nullptr);

  // G_LOG_LEVEL_MESSAGE is GTK advising rather than refusing ("GtkDialog mapped without a
  // transient parent. This is discouraged."): an E_NOTICE, so it reaches the developer through
  // the same channel without claiming something went wrong.
  int type = E_NOTICE;
  if ((bits & static_cast<unsigned>(G_LOG_LEVEL_WARNING)) != 0U) {
    type = E_WARNING;
  } else if ((bits & static_cast<unsigned>(G_LOG_LEVEL_CRITICAL)) != 0U) {
    type = mode == DiagnosticsMode::Fatal ? E_ERROR : E_WARNING;
  }
  record(type, std::string(domain != nullptr ? domain : "GLib") + ": " + message);
  return G_LOG_WRITER_HANDLED;
}

// What is still queued once the script ends - by a fatal report or a bailout - becomes a warning:
// it must not end the shutdown functions, nor replace a shutdown already happening.
void demote_queued() {
  for (Diagnostic &entry : GTK4_G(diagnostics)) {
    // a suspended flush leaves taken ones behind
    if (entry.type != reported) entry.type = E_WARNING;
  }
  GTK4_G(diagnostic_fatal_queued) = false;
}

// Hand one entry to the engine. False if it bailed out of the report - an engine fatal in the error
// handler, a compile error say - which the caller passes on once it has put its own state back.
bool report(const Diagnostic &entry, int type) {
  volatile bool done = true;  // set after the setjmp: a register copy would not survive the longjmp
  zend_try {
    if (entry.filename.empty()) {
      zend_error(type, "%s", entry.message.c_str());
    } else {
      zend_string *file = zend_string_init(entry.filename.c_str(), entry.filename.size(), false);
      zend_error_at(type, file, entry.lineno, "%s", entry.message.c_str());
      zend_string_release(file);
    }
  }
  zend_catch {
    done = false;
  }
  zend_end_try();
  return done;
}

// zend_interrupt_function: the VM's safe point. Report first, so a message keeps the
// frame it was raised under even if the extension we displaced switches frames.
void interrupt_handler(zend_execute_data *execute_data) {
  diagnostics_flush();
  if (previous_interrupt != nullptr) previous_interrupt(execute_data);
}

}  // namespace

// gtk4.diagnostics ini value -> mode. The empty string is Off: PHP's ini scanner reads `off`
// (and `no`, `false`, `none`) in a php.ini or a -d as the boolean false and hands the handler ""
// long before it gets here, so refusing it would make the documented `off` unsettable from
// anywhere but ini_set() - which is exactly what it did.
bool diagnostics_mode_from_name(const char *name, size_t len, DiagnosticsMode *out) {
  const std::string value(name, len);
  if (value == "fatal") {
    *out = DiagnosticsMode::Fatal;
  } else if (value == "warning") {
    *out = DiagnosticsMode::Warning;
  } else if (value == "stderr") {
    *out = DiagnosticsMode::Stderr;
  } else if (value == "off" || value.empty()) {
    *out = DiagnosticsMode::Off;
  } else {
    return false;
  }
  return true;
}

// Module init. The writer is process-wide and GLib allows exactly one, so it is installed
// unconditionally and decides per message what to do; every mode including Stderr is a
// branch inside it rather than a different installation.
void diagnostics_minit() {
  // GLib has no getter: setting the mask answers the old one, which goes straight back
  const GLogLevelFlags mask = g_log_set_always_fatal(static_cast<GLogLevelFlags>(G_LOG_FATAL_MASK));
  g_log_set_always_fatal(mask);
  always_fatal = static_cast<unsigned>(mask) & static_cast<unsigned>(G_LOG_LEVEL_MASK);
  g_log_set_writer_func(writer, nullptr, nullptr);
  previous_interrupt = zend_interrupt_function;
  zend_interrupt_function = interrupt_handler;
}

// The engine must not call into a module that is shut down. GLib's threads still log through the
// writer, which GLib offers no way to take back: the module stays mapped for it (pin_module(),
// src/gtk4.cpp), and request_thread, which nothing sets again, sends it to GLib's own writer.
void diagnostics_mshutdown() {
  zend_interrupt_function = previous_interrupt;
  previous_interrupt = nullptr;
  request_thread = false;
}

// The request's thread, as diagnostics_request_init() claimed it.
bool on_request_thread() {
  return ours();
}

// GLib's writer, not ours: on a foreign thread the writer hands this straight to stderr.
void refuse_foreign_thread(const char *type, const char *what) {
  g_warning(
      "php-gtk4: %s%s%s was called outside the PHP request's thread (on a thread of GLib's own, "
      "or after the request ended), so its PHP code did not run",
      type != nullptr ? type : "", type != nullptr ? "::" : "", what);
}

// Claim this thread: from here on its GLib messages are reported instead of printed.
void diagnostics_request_init() {
  request_thread = true;
}

// Anything still recorded when the request ends never reached a safe point. Report it as a
// warning rather than losing it - a fatal here would only replace the shutdown that is
// already happening - and what a throwing error handler leaves as PHP reports an uncaught one.
// Each report runs under zend_try: a bailout out of RSHUTDOWN ends the process at once
// (zend_deactivate_modules() calls _exit(1)), which would lose the rest. The bailout took the error
// handler along (zend_error_zstr_at() restores it only on return), so the rest go to PHP's own
// output, and it cleared EG(current_execute_data), enter_script_end()'s frame, which comes back.
void diagnostics_request_shutdown() {
  // a flush in a fiber its error handler suspended, which never went on (the script bailed out),
  // still holds the guard: left so, every flush here would return at once, and this loop never end
  GTK4_G(reporting_diagnostic) = false;
  demote_queued();
  zend_execute_data *frame = EG(current_execute_data);
  while (!GTK4_G(diagnostics).empty() || EG(exception) != nullptr) {
    zend_try {
      // What a throwing error handler raised: nothing can catch it now, and while it is pending the
      // next report would run no handler. A fatal, as PHP reports an uncaught one: no handler runs.
      if (EG(exception) != nullptr) {
        GTK4_G(reporting_diagnostic) = true;  // the safe point in its __toString() reports nothing
        zend_exception_error(EG(exception), E_ERROR);
        GTK4_G(reporting_diagnostic) = false;
        zend_clear_exception();  // one its __toString() threw, which the report named
      }
      diagnostics_flush();
    }
    zend_catch {
      EG(current_execute_data) = frame;
      GTK4_G(reporting_diagnostic) = false;
    }
    zend_end_try();
  }
  request_thread = false;
}

// php-gtk4's own report about a PHP-side problem: an E_WARNING at the next safe point.
void diagnostic(const char *format, ...) {
  va_list args;
  va_start(args, format);
  char *text = g_strdup_vprintf(format, args);
  va_end(args);
  DiagnosticsMode mode = ours() ? GTK4_G(diagnostics_mode) : DiagnosticsMode::Stderr;
  // raised by the error handler a report is being handed to: GLib's writer, as writer() does -
  // queued, it would go back to that handler, which may raise it again on every call
  if (ours() && GTK4_G(reporting_diagnostic)) mode = DiagnosticsMode::Stderr;
  switch (mode) {
    case DiagnosticsMode::Stderr: {
      // GLib's writer itself: g_warning() would pass through writer(), which under `off` drops it
      const GLogField field{.key = "MESSAGE", .value = text, .length = -1};
      g_log_writer_default(G_LOG_LEVEL_WARNING, &field, 1, nullptr);
      break;
    }
    // `off` silences GLib, not the script: what is reported here (an uncaught exception from a
    // handler above all) is the script's own error, which nothing else would ever show
    case DiagnosticsMode::Off:
    case DiagnosticsMode::Fatal:
    case DiagnosticsMode::Warning:
      record(E_WARNING, text);
      break;
  }
  g_free(text);
}

// Hand the recorded messages to the engine, one at a time in queue order. Reporting one runs a
// user error handler, which may call back into GTK: what GLib says meanwhile goes to its own
// writer (writer()), so nothing joins the queue while it is reported and a nested flush returns
// at once. While an exception is in flight zend_error() runs no user handler (the call is
// refused, the report lost), so only a fatal one goes then - E_ERROR runs none and ends the
// request - and the rest wait for the safe point after the catch: a handler that throws stops the
// loop the same way.
// An E_ERROR is reported without the engine's bailout, whose longjmp would skip this function's
// locals and, under run(), every GLib and C++ frame up to the script (RunningLoop's destructor
// among them): it ends the script the way exit() does, by an unwind exit every boundary passes
// on and run() returns for, as an exhausted memory limit does. What else is queued becomes a
// warning; nothing is reported while an exit unwinds, the rest at a later safe point or in
// RSHUTDOWN.
void diagnostics_flush() {
  if (GTK4_G(reporting_diagnostic)) return;
  GTK4_G(reporting_diagnostic) = true;
  std::vector<Diagnostic> &queue = GTK4_G(diagnostics);
  // Taken entries are marked and erased once at the end: erasing each off the front moves the
  // whole queue every time, quadratic for a burst. A flush that meets none and takes none leaves
  // the queue as it is: one runs at every safe point an exception is in flight at, and a burst of
  // caught refusals has one per refusal.
  size_t head = 0;
  bool marked = false;
  bool bailed = false;
  while (head < queue.size()) {
    if (queue[head].type == reported) {
      marked = true;
      head++;
      continue;
    }
    auto next = queue.begin() + static_cast<std::ptrdiff_t>(head);
    if (EG(exception) != nullptr) {
      if (zend_is_unwind_exit(EG(exception)) || zend_is_graceful_exit(EG(exception))) break;
      if (!GTK4_G(diagnostic_fatal_queued)) break;  // the search below finds nothing: skip it
      next = std::ranges::find_if(next, queue.end(),
                                  [](const Diagnostic &entry) { return entry.type == E_ERROR; });
      if (next == queue.end()) break;
    }
    const Diagnostic entry = std::move(*next);
    next->type = reported;
    marked = true;
    const bool fatal = entry.type == E_ERROR;
    if (!report(entry, fatal ? E_ERROR | E_DONT_BAIL : entry.type)) {
      demote_queued();  // the bailout ends the script, as a fatal one does
      bailed = true;
      break;
    }
    if (fatal) {
      // The report took (and reported) any exception in flight. There is always a frame: only the
      // VM's interrupt flushes an E_ERROR, RSHUTDOWN made every entry a warning first.
      if (EG(current_execute_data) != nullptr) zend_throw_unwind_exit();
      demote_queued();  // the first fatal ends the script
    }
  }
  if (marked) std::erase_if(queue, [](const Diagnostic &entry) { return entry.type == reported; });
  // what waits: the next safe point asks again, until the exception is caught
  if (!queue.empty()) zend_atomic_bool_store_ex(&EG(vm_interrupt), true);
  GTK4_G(reporting_diagnostic) = false;
  // on to whoever waits for the bailout, now that the queue and the guard are put back: left set,
  // the guard sent every later GTK message of the request (a shutdown function's) past the handler
  if (bailed) zend_bailout();
}

// QuietProbe: GLib's messages dropped for its lifetime (diagnostics.h).
QuietProbe::QuietProbe() : outer(quiet) {
  quiet = true;
}

// QuietProbe: the previous state back.
QuietProbe::~QuietProbe() {
  quiet = outer;
}

// The buffer of the boxed GtkTextIter in `iter`, nullptr for none or a stale one (see the header).
GtkTextBuffer *text_iter_buffer(const GValue *iter) {
  return text_iter_buffer(static_cast<const GtkTextIter *>(g_value_get_boxed(iter)));
}

// The same for the iterator itself.
GtkTextBuffer *text_iter_buffer(const GtkTextIter *iter) {
  if (iter == nullptr) return nullptr;
  const QuietProbe quiet;  // a stale iterator: GTK warns and answers NULL
  return gtk_text_iter_get_buffer(iter);
}

// Refuses an iterator GTK would only complain about, or follow into another buffer (the header).
bool check_text_iter(gconstpointer iter, GtkTextBuffer *buffer, const char *of, uint32_t arg) {
  if (iter == nullptr) return true;
  const GtkTextBuffer *own = text_iter_buffer(static_cast<const GtkTextIter *>(iter));
  if (own == nullptr) {
    zend_argument_value_error(arg,
                              "must be an iterator made since the buffer's text last changed (that "
                              "makes every iterator stale)");
    return false;
  }
  if (buffer == nullptr || own == buffer) return true;
  zend_argument_value_error(arg, "must be an iterator of %s", of);
  return false;
}

// The same for `$this` of a GtkTextIter method (the header).
bool check_text_iter_self(const GtkTextIter *self, const char *method) {
  if (text_iter_buffer(self) != nullptr) return true;
  zend_throw_exception_ex(spl_ce_LogicException, 0,
                          "GtkTextIter::%s(): the iterator is stale - the buffer's text changed "
                          "since it was made; get a new one, or keep a GtkTextMark",
                          method);
  return false;
}

// Gives GTK back the iterator PHP worked with (the header).
void text_iter_back(GtkTextIter *iter, zval *handle, GtkTextBuffer *buffer, bool out) {
  if (iter == nullptr || (!out && text_iter_buffer(iter) != nullptr)) return;
  const auto *left = static_cast<const GtkTextIter *>(unwrap_boxed(handle, GTK_TYPE_TEXT_ITER));
  if (left != nullptr && text_iter_buffer(left) == buffer) *iter = *left;
}

}  // namespace phpgtk
