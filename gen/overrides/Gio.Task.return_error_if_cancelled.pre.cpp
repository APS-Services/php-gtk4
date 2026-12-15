/**
 * Checks if $task's #GCancellable has been cancelled, and if so, sets $task's error accordingly
 * and completes the task (see g_task_return_pointer() for more discussion of exactly what this
 * means).
 *
 * A cancellation it reports is the task's result, like a return_*() call's (see the prelude).
 */
if (task_has_result(self)) {  // GLib asserts '!task->result_set' and answers FALSE
  zend_throw_exception_ex(spl_ce_LogicException, 0, "%s(): the task already has a result",
                          ZSTR_VAL(EX(func)->common.function_name));
  RETURN_THROWS();
}
