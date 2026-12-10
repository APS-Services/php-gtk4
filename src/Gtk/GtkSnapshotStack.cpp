// What PHP pushed onto a GtkSnapshot, checked before each call reaches GTK (GtkSnapshotStack.h).
#include "GtkSnapshotStack.h"

#include <string>
#include <string_view>

using namespace phpgtk;

namespace {

// Per snapshot, in its qdata. GTK's own state stack is private, so this mirrors PHP's part of it.
struct Stack {
  std::string entries;    // innermost last: 'p' per pop() a push_*() owes, 's' per save()
  std::size_t floor = 0;  // entries below it are the caller's, which lent the snapshot to a vfunc
  unsigned lent = 0;      // vfunc calls running with the snapshot
  bool own = true;        // PHP made it; one GTK made is only PHP's while lent
  bool finished = false;  // to_node()/to_paintable() emptied GTK's stack
};

// qdata key of a snapshot's Stack.
GQuark stack_quark() {
  static GQuark q = g_quark_from_static_string("php-gtk4-snapshot-stack");
  return q;
}

// GDestroyNotify of that qdata.
void free_stack(gpointer data) {
  delete static_cast<Stack *>(data);
}

// The snapshot's Stack, made on first sight. A snapshot PHP made reaches GTK only through a method
// that books it here first (own); one a vfunc loan sees first is GTK's.
Stack &stack_of(GObject *snapshot, bool own) {
  auto *s = static_cast<Stack *>(g_object_get_qdata(snapshot, stack_quark()));
  if (s == nullptr) {
    s = new Stack();
    s->own = own;
    g_object_set_qdata_full(snapshot, stack_quark(), s, free_stack);
  }
  return *s;
}

// Why PHP may not draw into the snapshot at all ("the snapshot <why>"), nullptr when it may.
const char *unusable(const Stack &s) {
  if (s.finished) return "is finished - to_node()/to_paintable() took its nodes";
  if (!s.own && s.lent == 0) return "was lent to a vfunc that has returned - it is GTK's again";
  return nullptr;
}

// The LogicException of GtkSnapshot::<method>(); false for the caller to return.
bool refuse(const char *method, const char *why) {
  zend_throw_exception_ex(spl_ce_LogicException, 0, "%s(): %s", method, why);
  return false;
}

}  // namespace

// GtkSnapshot::<method>() is about to call GTK on `self` (generated, STATEFUL_HANDLES).
bool phpgtk::snapshot_step(GtkSnapshot *self, const char *method) {
  Stack &s = stack_of(G_OBJECT(self), true);
  if (const char *why = unusable(s)) {
    zend_throw_exception_ex(spl_ce_LogicException, 0, "%s(): the snapshot %s", method, why);
    return false;
  }
  const std::string_view m(method);
  const bool pop = m == "pop";
  if (pop || m == "restore") {
    // gtk_snapshot_pop() pops through saves and restore() refuses a push, but both are misuse
    // GTK warns about: only the matching call takes PHP's last entry.
    if (s.entries.size() <= s.floor) {
      return refuse(method, pop ? "nothing PHP pushed is left to pop"
                                : "nothing PHP saved is left to restore");
    }
    if (s.entries.back() != (pop ? 'p' : 's')) {
      return refuse(method,
                    pop ? "restore() the last save() first" : "pop() the last push_*() first");
    }
    s.entries.pop_back();
  } else if (m == "save") {
    s.entries += 's';
  } else if (m.starts_with("push_")) {
    // a blend, mask or cross-fade records two children, each one ended by a pop()
    s.entries.append(m == "push_blend" || m == "push_mask" || m == "push_cross_fade" ? 2 : 1, 'p');
  } else if (m == "to_node" || m == "to_paintable") {
    if (s.lent > 0) {
      return refuse(method,
                    "the snapshot belongs to the caller of this vfunc - only it can finish it");
    }
    s.finished = true;
  }
  return true;
}

// A snapshot argument of a method that hands it to GTK (generated, STATEFUL_HANDLES).
bool phpgtk::snapshot_arg_usable(GObject *snapshot, uint32_t arg) {
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_SNAPSHOT() macro expansion
  if (!GTK_IS_SNAPSHOT(snapshot)) {
    // a PHP subclass of the abstract GdkSnapshot: GTK only ever draws into a GtkSnapshot
    zend_argument_type_error(arg, "must be a GtkSnapshot, %s given", G_OBJECT_TYPE_NAME(snapshot));
    return false;
  }
  if (const char *why = unusable(stack_of(snapshot, true))) {
    zend_argument_error(spl_ce_LogicException, arg, "%s", why);
    return false;
  }
  return true;
}

// Lend: what is on the stack now is the caller's.
SnapshotLoan::SnapshotLoan(GObject *snapshot) : lent(snapshot) {
  if (snapshot == nullptr) return;
  Stack &s = stack_of(snapshot, false);
  caller_floor = s.floor;
  s.floor = s.entries.size();
  s.lent++;
}

// Give back. What PHP left pushed stays booked: GTK's stack still has it.
SnapshotLoan::~SnapshotLoan() {
  if (lent == nullptr) return;
  Stack &s = stack_of(lent, false);
  s.floor = caller_floor;
  s.lent--;
}
