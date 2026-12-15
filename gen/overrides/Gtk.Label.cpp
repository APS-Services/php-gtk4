// GtkLabel's claim on the primary selection. A label that select_region() gave a selection puts
// its content provider on the primary clipboard, and only unrealize takes it off again: a label
// that was never realized leaves it there when it goes. GTK before 4.14.6 does not clear the
// provider's pointer to the label either (gtk_label_clear_provider_info() came with 4.14.6), so
// the next claim on that clipboard - another label's, or WebKit's from a main loop iteration much
// later - made gtk_label_content_detach() write into the freed label (issue 96).

namespace {

// Marks the content provider a label's weak notify was installed for, and on the provider the
// clipboard it was put on.
GQuark primary_claim_quark() {
  static GQuark quark = g_quark_from_static_string("php-gtk4-primary-claim");
  return quark;
}

// GWeakNotify: the label is being disposed. Its claim goes with it; the provider's detach
// still finds the label, which is not finalized yet.
void release_primary_claim(gpointer data, GObject *label) {
  // a label that lives on after a dispose (Gtk::testing_run_dispose()) is watched afresh
  g_object_set_qdata(label, primary_claim_quark(), nullptr);
  auto *content = GDK_CONTENT_PROVIDER(data);
  auto *clipboard = GDK_CLIPBOARD(g_object_get_qdata(G_OBJECT(content), primary_claim_quark()));
  if (gdk_clipboard_get_content(clipboard) == content)
    gdk_clipboard_set_content(clipboard, nullptr);
  g_object_unref(clipboard);
  g_object_unref(content);
}

// After a select_region(): when the label holds a selection, its provider is the clipboard's
// content. One weak notify per label, for its current provider (it gets a new one when it is
// made selectable again).
void watch_primary_claim(GtkLabel *label) {
  if (!gtk_label_get_selection_bounds(label, nullptr, nullptr)) return;
  GdkClipboard *clipboard = gtk_widget_get_primary_clipboard(GTK_WIDGET(label));
  GdkContentProvider *content = gdk_clipboard_get_content(clipboard);
  if (content == nullptr || !g_str_equal(G_OBJECT_TYPE_NAME(content), "GtkLabelContent")) return;
  gpointer watched = g_object_get_qdata(G_OBJECT(label), primary_claim_quark());
  if (watched == content) return;
  if (watched != nullptr) {
    // the provider of before the label was made selectable again: no longer this label's
    g_object_weak_unref(G_OBJECT(label), release_primary_claim, watched);
    release_primary_claim(watched, G_OBJECT(label));
  }
  g_object_set_qdata(G_OBJECT(label), primary_claim_quark(), content);
  g_object_set_qdata(G_OBJECT(content), primary_claim_quark(), g_object_ref(clipboard));
  g_object_weak_ref(G_OBJECT(label), release_primary_claim, g_object_ref(content));
}

}  // namespace
