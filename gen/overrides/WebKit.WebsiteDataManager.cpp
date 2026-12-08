// remove() takes a GList of WebKitWebsiteData, which the generator does not map as an input, so it
// is an override (WebKit.WebsiteDataManager.remove.cpp) and needs its own trampoline.
#include "core/boxed.h"

namespace {

// AsyncReadyCallback trampoline for WebKitWebsiteDataManager::remove(): wraps the C arguments,
// invokes the PHP callable once and releases it (async scope).
void cb_remove_callback(GObject *source_object, GAsyncResult *res, gpointer data) {
  auto *cb = static_cast<Callback *>(data);
  std::array<zval, 2> args{};
  zval *argv = args.data();
  wrap(source_object != nullptr ? G_OBJECT(source_object) : nullptr, &argv[0]);
  wrap(res != nullptr ? G_OBJECT(res) : nullptr, &argv[1]);
  zval ret;
  callback_invoke(cb, 2, argv, &ret);
  if (!Z_ISUNDEF(ret)) zval_ptr_dtor(&ret);
  for (zval &arg : args) zval_ptr_dtor(&arg);
  callback_free(cb);
  callback_drain();
}

}  // namespace
