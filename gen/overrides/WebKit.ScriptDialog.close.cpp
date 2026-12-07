/**
 * public function close(): void
 * Close the dialog: the page's alert(), confirm(), prompt() or beforeunload confirmation returns,
 * with the answer confirm_set_confirmed() or prompt_set_text() gave. The dialog closes once the
 * main loop is back at the depth of the call, not during it - the page gets its answer when the
 * loop runs again - so a ::script-dialog handler may close it right away, and may go on to run
 * the loop itself: WebKit releases the dialog after the handler through a pointer that closing
 * clears, and a close during the emission would hand it NULL.
 */
ZEND_METHOD(Gtk4_WebKitScriptDialog, close) {
  ZEND_PARSE_PARAMETERS_NONE();
  WebKitScriptDialog *self = PHPGTK_BOXED_SELF(WebKitScriptDialog);
  schedule_close(self, g_main_depth(), 0);
}
