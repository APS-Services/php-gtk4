/**
 * The task's result, or a Gtk4\GError when it failed.
 *
 * A task has no result until something sets one; asking early is a GLib CRITICAL
 * (`task->result_set`) followed by a made-up zero, which is indistinguishable from a real
 * result. See the prelude for how "has a result" is decided.
 */
if (!task_has_result(self)) {
  zend_throw_exception(spl_ce_LogicException,
                       "Gtk4\\GTask::propagate_boolean(): the task has no result yet", 0);
  RETURN_THROWS();
}
