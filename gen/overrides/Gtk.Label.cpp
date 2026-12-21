// GtkLabel's claim on the primary selection. A label with a selection puts its content provider on
// the primary clipboard - select_region(), GTK's `selection.select-all` action, `move-cursor` with
// an extended selection, select-on-focus - and only unrealize takes it off again: a label that was
// never realized leaves it there when it goes. GTK before 4.14.6 does not clear the provider's
// pointer to the label either (gtk_label_clear_provider_info() came with 4.14.6), so the next claim
// on that clipboard - another label's, or WebKit's from a main loop iteration much later - made
// gtk_label_content_detach() write into the freed label (issue 96). So every label's dispose gives
// the claim up, whichever way the selection was made: GtkLabel's dispose is wrapped once, in MINIT.

#include "classes.h"

namespace {

void (*label_dispose)(GObject *) = nullptr;  // GtkLabel's own, while the wrapper is installed

// GObjectClass.dispose of GtkLabel (and of every subclass that inherits it). A label with a
// selection is the one that holds the primary claim: a later claim detaches the earlier label's
// content, which clears that label's selection.
void dispose_giving_up_primary(GObject *object) {
  GtkWidget *widget = GTK_WIDGET(object);
  if (gtk_widget_get_display(widget) != nullptr &&
      gtk_label_get_selection_bounds(GTK_LABEL(object), nullptr, nullptr)) {
    GdkClipboard *clipboard = gtk_widget_get_primary_clipboard(widget);
    GdkContentProvider *content = gdk_clipboard_get_content(clipboard);
    // GtkLabelContent is GTK-private, hence the name; LabelTest fails if GTK renames it
    if (content != nullptr && g_str_equal(G_OBJECT_TYPE_NAME(content), "GtkLabelContent")) {
      gdk_clipboard_set_content(clipboard, nullptr);  // the detach still finds the label
    }
  }
  label_dispose(object);
}

}  // namespace

namespace phpgtk {

// MINIT: wrap GtkLabel's dispose (the class is initialized here; that needs no display). A subclass
// GType initialized later, GTK's own or a PHP one, copies the wrapped slot from this class.
void label_primary_claim_minit() {
  auto *klass = static_cast<GObjectClass *>(g_type_class_ref(GTK_TYPE_LABEL));
  if (klass->dispose == dispose_giving_up_primary) return;
  label_dispose = klass->dispose;
  klass->dispose = dispose_giving_up_primary;
}

// MSHUTDOWN: GtkLabel's own dispose again; the wrapper lives in this module, which may be unloaded.
// Subclasses keep their copy, as they keep the subtype thunks: no label is disposed after this.
void label_primary_claim_mshutdown() {
  auto *klass = static_cast<GObjectClass *>(g_type_class_peek(GTK_TYPE_LABEL));
  if (klass == nullptr || klass->dispose != dispose_giving_up_primary) return;
  klass->dispose = label_dispose;
  g_type_class_unref(klass);
}

}  // namespace phpgtk
