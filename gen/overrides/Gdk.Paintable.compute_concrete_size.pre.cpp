/**
 * Applies the sizing algorithm outlined in the CSS Image spec to the given $paintable.
 *
 * GDK states the algorithm's own domain as four `g_return_if_fail()`s - a specified size is
 * either 0 ("not specified") or positive, and a default size has to be positive - and answers
 * `[0.0, 0.0]` when one is violated. That is a value the script can build from arithmetic, so
 * the range is checked here rather than left to GTK's precondition.
 */
if (specified_width < 0) {
  zend_argument_value_error(1, "must be greater than or equal to 0");
  RETURN_THROWS();
}
if (specified_height < 0) {
  zend_argument_value_error(2, "must be greater than or equal to 0");
  RETURN_THROWS();
}
if (default_width <= 0) {
  zend_argument_value_error(3, "must be greater than 0");
  RETURN_THROWS();
}
if (default_height <= 0) {
  zend_argument_value_error(4, "must be greater than 0");
  RETURN_THROWS();
}
