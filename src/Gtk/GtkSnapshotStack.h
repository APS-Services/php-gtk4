// What PHP pushed onto a GtkSnapshot, so a call in the wrong order is a LogicException rather than
// GTK's abort: a pop() or restore() without its push_*() or save() empties GTK's state stack, and
// every later call asserts on it; so does any call after to_node()/to_paintable(). A snapshot GTK
// lends to a vfunc (a widget's or a paintable's snapshot slot) keeps what the caller pushed below
// PHP's reach. Wired up through STATEFUL_HANDLES in gen/gir/config.php.
#pragma once
#include "php_gtk4.h"

#include <cstddef>

namespace phpgtk {

// GtkSnapshot::<method>() is about to call GTK on `self`: false with a LogicException pending when
// the call would break the snapshot, else the method's effect on the stack is booked.
bool snapshot_step(GtkSnapshot *self, const char *method);

// A snapshot handed to a method as argument `arg` (snapshot_child(), GdkPaintable::snapshot()):
// false with an exception pending when GTK cannot draw into it.
bool snapshot_arg_usable(GObject *snapshot, uint32_t arg);

// A vfunc thunk lends GTK's snapshot to PHP for the call, and a method taking a snapshot lends it
// to GTK for its C call, which may run PHP (a draw func that captured it): PHP may pop only what it
// pushes meanwhile, may not finish it, and may not touch GTK's own once GTK has it back.
class SnapshotLoan {
 public:
  explicit SnapshotLoan(GObject *snapshot);
  ~SnapshotLoan();
  SnapshotLoan(const SnapshotLoan &) = delete;
  SnapshotLoan &operator=(const SnapshotLoan &) = delete;
  SnapshotLoan(SnapshotLoan &&) = delete;
  SnapshotLoan &operator=(SnapshotLoan &&) = delete;

 private:
  GObject *lent;
  std::size_t caller_floor = 0;
};

}  // namespace phpgtk
