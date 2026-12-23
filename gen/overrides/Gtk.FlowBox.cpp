// The create func of GtkFlowBox::bind_model() (GIR scope "notified"): the PHP callable lives in a
// Callback owned by GTK, and the teardown clear hook makes the box drop it again by unbinding the
// model. The setters' funcs are generated.
#include "core/callback.h"
#include "core/teardown.h"
#include "core/error.h"

namespace {

// GtkFlowBoxCreateWidgetFunc trampoline: (GObject $item) -> GtkWidget, one child per model item.
// Transfer full, so GTK is handed a reference of its own; a throw or a return that is not a
// widget is reported and answered with an empty label, because GTK dereferences a NULL child.
GtkWidget *flow_box_create_widget_func(gpointer item, gpointer data) {
  auto *cb = static_cast<Callback *>(data);
  const BusyRun busy_run(cb);  // until GTK has its answer (core/callback.h)
  zval arg;
  wrap(static_cast<GObject *>(item), &arg);
  zval retval;
  const char *origin = cb->origin;  // the call (or a __toString()) may free cb
  const bool ok = callback_invoke(cb, 1, &arg, &retval);
  GtkWidget *widget = nullptr;
  if (ok && !Z_ISUNDEF(retval) && Z_TYPE(retval) == IS_OBJECT) {
    GObject *obj = unwrap(&retval, GTK_TYPE_WIDGET);
    // GTK puts it into a row: a window there aborted GTK once shown (gtk_css_node_validate())
    if (obj != nullptr && GTK_IS_ROOT(obj)) {
      zend_value_error("%s(): the create function must not return a window", origin);
    } else if (obj != nullptr) {
      widget = GTK_WIDGET(g_object_ref(obj));  // transfer full
    }
  }
  if (widget == nullptr) {
    if (EG(exception) == nullptr && ok) {
      zend_type_error("%s(): the create function must return a GtkWidget", origin);
    }
    report_pending_exception(origin);
    widget = gtk_label_new(nullptr);
  }
  zval_ptr_dtor(&retval);
  zval_ptr_dtor(&arg);
  return widget;
}

// teardown clear hook: unbind the model, which drops the PHP callable with it.
void flow_box_create_widget_func_clear(GObject *owner) {
  gtk_flow_box_bind_model(GTK_FLOW_BOX(owner), nullptr, nullptr, nullptr, nullptr);
}

}  // namespace
