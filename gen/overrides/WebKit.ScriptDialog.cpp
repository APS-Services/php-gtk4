// WebKitScriptDialog::close() deferred until the ::script-dialog emission it may be called from
// has unwound (see the method's docblock).
namespace {

// A close() waiting for the main loop to come back to the depth it was called at.
struct PendingClose {
  WebKitScriptDialog *dialog;
  int depth;
};

void schedule_close(WebKitScriptDialog *dialog, int depth, guint interval_ms);

// Source callback of a pending close: closes once no dispatch deeper than the caller's runs, so a
// main loop the handler pumps itself (still inside the emission) does not close it early.
// shortcut: a close() called from a callback *inside* such a nested loop records that loop's depth
// and can still close during the emission; knowing when the emission ends needs the web view,
// which a dialog does not name - track it with a WebKitWebView::script-dialog hook if an
// application needs that pattern.
gboolean run_close(gpointer data) {
  auto *pending = static_cast<PendingClose *>(data);
  if (g_main_depth() > MAX(pending->depth, 1)) {
    schedule_close(pending->dialog, pending->depth, 10);   // a timeout: a nested loop does not spin
    return G_SOURCE_REMOVE;
  }
  webkit_script_dialog_close(pending->dialog);
  return G_SOURCE_REMOVE;
}

// Destroy notify of a pending close's source: drops the dialog reference it held.
void free_close(gpointer data) {
  auto *pending = static_cast<PendingClose *>(data);
  webkit_script_dialog_unref(pending->dialog);
  g_free(pending);
}

// Queue a close of dialog for when the loop is back at depth (an idle, or after interval_ms).
void schedule_close(WebKitScriptDialog *dialog, int depth, guint interval_ms) {
  auto *pending = g_new0(PendingClose, 1);
  pending->dialog = webkit_script_dialog_ref(dialog);
  pending->depth = depth;
  if (interval_ms == 0) {
    g_idle_add_full(G_PRIORITY_DEFAULT, run_close, pending, free_close);
  } else {
    g_timeout_add_full(G_PRIORITY_DEFAULT, interval_ms, run_close, pending, free_close);
  }
}

}  // namespace
