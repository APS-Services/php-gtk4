/**
 * Set the task's result and schedule its callback.
 *
 * Marks the task as having an answer so propagate_boolean() can tell it apart from a fresh one
 * (see the prelude).
 */
if (task_has_result(self)) {  // GLib asserts '!task->ever_returned' and drops the second result
  zend_throw_exception_ex(spl_ce_LogicException, 0, "%s(): the task already has a result",
                          ZSTR_VAL(EX(func)->common.function_name));
  RETURN_THROWS();
}
