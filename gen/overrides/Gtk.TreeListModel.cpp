// GtkTreeListModelCreateModelFunc (notified scope): the PHP callable that answers with a row's
// children lives in a Callback owned by GTK. Unlike a filter or sorter func, a tree model has no
// setter to take it back, so the Callback is also kept as qdata on the model: request teardown
// looks it up there and parks the callable (the struct itself stays until GTK's notify runs).
#include "core/callback.h"
#include "core/teardown.h"
#include "core/error.h"

namespace {

// Where the model keeps its Callback for the teardown hook below.
const char *const CREATE_FUNC_KEY = "php-gtk4-create-model-func";

// The create func's user data: the Callback, and the tree it answers for (unowned: GTK frees this
// when it finalizes that tree; nullptr while gtk_tree_list_model_new() is still running).
struct TreeFunc {
  Callback *cb;
  GObject *tree;
};

// GtkTreeListModelCreateModelFunc trampoline: (GObject $item) -> ?GListModel. Null means "$item
// is a leaf"; anything else that is not a GListModel is a TypeError through the boundary, and a
// model built on the tree itself a ValueError (GTK would listen to it in a cycle, a SIGSEGV); the
// row stays a leaf either way.
GListModel *create_model_func(gpointer item, gpointer data) {
  auto *tf = static_cast<TreeFunc *>(data);
  Callback *cb = tf->cb;
  GObject *tree = tf->tree;  // the call may free tf with cb, like cb below
  const BusyRun busy_run(cb);  // until GTK has its answer (core/callback.h)
  if (Z_ISUNDEF(cb->callable)) return nullptr;  // disarmed (core/teardown)
  zval arg;
  wrap(static_cast<GObject *>(item), &arg);
  zval retval;
  const char *origin = cb->origin;  // the call (or a __toString()) may free cb
  const bool ok = callback_invoke(cb, 1, &arg, &retval);
  GListModel *children = nullptr;
  if (ok && !Z_ISUNDEF(retval) && Z_TYPE(retval) != IS_NULL) {
    GObject *obj = Z_TYPE(retval) == IS_OBJECT ? unwrap(&retval, G_TYPE_LIST_MODEL) : nullptr;
    if (obj != nullptr && tree != nullptr && model_reaches(obj, tree)) {
      zend_value_error("%s(): the create function returned a model built on this tree", origin);
      report_pending_exception(origin);
    } else if (obj != nullptr) {
      children = G_LIST_MODEL(g_object_ref(obj));  // transfer full
    } else {
      if (EG(exception) == nullptr) {
        zend_type_error("%s(): the create function must return a GListModel or null", origin);
      }
      report_pending_exception(origin);
    }
  }
  zval_ptr_dtor(&retval);
  zval_ptr_dtor(&arg);
  return children;
}

// GDestroyNotify: GTK dropped the create func (the model was finalized).
void create_model_func_free(gpointer data) {
  auto *tf = static_cast<TreeFunc *>(data);
  teardown_untrack_notified(tf->cb);
  callback_free(tf->cb);
  g_free(tf);
}

// teardown clear hook: the model keeps its create func to the grave, so release the callable
// while Zend is up and leave an inert Callback behind for GTK's notify.
void create_model_func_clear(GObject *owner) {
  auto *cb = static_cast<Callback *>(g_object_get_data(owner, CREATE_FUNC_KEY));
  if (cb == nullptr || Z_ISUNDEF(cb->callable)) return;
  zval callable = cb->callable;
  ZVAL_UNDEF(&cb->callable);
  callback_park(&callable);
}

}  // namespace
